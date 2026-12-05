import path from 'node:path';
import fs from 'node:fs';

class Database {
  constructor(dialect, handle, closeHandle) {
    this.dialect = dialect;
    this.handle = handle;
    this.closeHandle = closeHandle;
  }

  async all(sql, params = []) {
    if (this.dialect === 'sqlite') {
      return this.handle.prepare(sql).all(...params);
    }

    const [rows] = await this.handle.query(sql, params);

    return rows;
  }

  async get(sql, params = []) {
    const rows = await this.all(sql, params);

    return rows[0] || null;
  }

  async run(sql, params = []) {
    if (this.dialect === 'sqlite') {
      const result = this.handle.prepare(sql).run(...params);

      return {
        changes: Number(result.changes || 0),
        lastInsertRowid: result.lastInsertRowid,
      };
    }

    const [result] = await this.handle.query(sql, params);

    return {
      changes: Number(result.affectedRows || 0),
      lastInsertRowid: result.insertId,
    };
  }

  async transaction(callback) {
    if (this.dialect === 'sqlite') {
      this.handle.exec('BEGIN IMMEDIATE');

      try {
        const result = await callback(this);
        this.handle.exec('COMMIT');

        return result;
      } catch (error) {
        try {
          this.handle.exec('ROLLBACK');
        } catch {
          // ignore rollback failure
        }

        throw error;
      }
    }

    const connection = await this.handle.getConnection();

    try {
      await connection.beginTransaction();
      const scoped = new Database('mysql', connection, async () => {});
      const result = await callback(scoped);
      await connection.commit();

      return result;
    } catch (error) {
      try {
        await connection.rollback();
      } catch {
        // ignore rollback failure
      }

      throw error;
    } finally {
      connection.release();
    }
  }

  async close() {
    await this.closeHandle();
  }
}

export async function createDatabase(config) {
  if (config.db.connection === 'sqlite') {
    let DatabaseSync;

    try {
      ({ DatabaseSync } = await import('node:sqlite'));
    } catch (error) {
      throw new Error(`SQLite requires Node.js 22+: ${error.message}`);
    }

    const file = config.db.sqlitePath;

    if (file !== ':memory:') {
      fs.mkdirSync(path.dirname(file), { recursive: true });
    }

    const handle = new DatabaseSync(file);
    const requestedJournal = String(config.env?.DB_JOURNAL_MODE || 'WAL').toUpperCase();
    const journalMode = ['WAL', 'MEMORY', 'DELETE', 'TRUNCATE', 'PERSIST'].includes(requestedJournal)
      ? requestedJournal
      : 'WAL';
    handle.exec(`PRAGMA journal_mode = ${journalMode}`);
    handle.exec('PRAGMA busy_timeout = 5000');
    handle.exec('PRAGMA foreign_keys = ON');

    return new Database('sqlite', handle, async () => {
      handle.close();
    });
  }

  if (['mysql', 'mariadb'].includes(config.db.connection)) {
    let mysql;

    try {
      mysql = await import('mysql2/promise');
    } catch (error) {
      throw new Error(`MySQL requires the mysql2 package: ${error.message}`);
    }

    const pool = mysql.createPool({
      host: config.db.host,
      port: config.db.port,
      user: config.db.username,
      password: config.db.password,
      database: config.db.database,
      waitForConnections: true,
      connectionLimit: Math.max(2, config.db.poolSize || 10),
      queueLimit: 0,
      charset: 'utf8mb4',
      dateStrings: true,
      supportBigNumbers: true,
      bigNumberStrings: false,
    });

    await pool.query('SELECT 1');

    return new Database('mysql', pool, async () => {
      await pool.end();
    });
  }

  throw new Error(`Unsupported DB_CONNECTION: ${config.db.connection}`);
}
