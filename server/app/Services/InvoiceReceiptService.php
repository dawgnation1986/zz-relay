<?php

namespace App\Services;

use App\Models\InvoiceRequest;
use App\Models\Setting;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

class InvoiceReceiptService
{
    private const WIDTH = 1240;

    private const HEIGHT = 1754;

    public function generate(InvoiceRequest $invoice): InvoiceRequest
    {
        $invoice->loadMissing(['user', 'order']);
        $font = $this->fontPath();
        $jpeg = $this->renderJpeg($invoice, $font);
        $pdf = $this->jpegPdf($jpeg, self::WIDTH, self::HEIGHT);

        $directory = public_path('invoices');
        File::ensureDirectoryExists($directory);

        $filename = 'receipt-'.$invoice->id.'-'.Str::random(20).'.pdf';
        if (file_put_contents($directory.DIRECTORY_SEPARATOR.$filename, $pdf) === false) {
            throw new RuntimeException('电子收据写入失败，请检查 public/invoices 目录权限');
        }

        if ($invoice->invoice_file && str_starts_with((string) $invoice->invoice_file, 'invoices/')) {
            $old = public_path((string) $invoice->invoice_file);
            if (is_file($old)) {
                @unlink($old);
            }
        }

        $invoice->update([
            'invoice_file' => 'invoices/'.$filename,
            'invoice_file_name' => '电子收据-'.($invoice->order?->order_no ?: $invoice->id).'.pdf',
        ]);

        return $invoice->fresh()->load(['user', 'order']);
    }

    private function renderJpeg(InvoiceRequest $invoice, string $font): string
    {
        $font = $this->gdSafeFontPath($font);
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imageantialias($image, true);

        $white = imagecolorallocate($image, 255, 255, 255);
        imagefilledrectangle($image, 0, 0, self::WIDTH, self::HEIGHT, $white);

        // 顶部品牌区
        imagefilledrectangle($image, 0, 0, self::WIDTH, 250, imagecolorallocate($image, 15, 23, 42));
        imagefilledrectangle($image, 0, 250, self::WIDTH, 258, imagecolorallocate($image, 37, 99, 235));
        imagefilledellipse($image, 1080, 60, 260, 260, imagecolorallocate($image, 30, 41, 59));
        imagefilledellipse($image, 1170, 210, 150, 150, imagecolorallocate($image, 37, 99, 235));

        $siteName = (string) Setting::get('site_name', 'ZZ Relay');
        $this->text($image, 80, 100, 30, $font, '#ffffff', $siteName);
        $this->text($image, 80, 170, 52, $font, '#ffffff', '电子收据');
        $this->text($image, 80, 212, 16, $font, '#94a3b8', 'ELECTRONIC RECEIPT');

        $receiptNo = 'RCPT-'.str_pad((string) $invoice->id, 6, '0', STR_PAD_LEFT).'-'.($invoice->issued_at?->format('Ymd') ?: now()->format('Ymd'));
        $this->text($image, 80, 310, 18, $font, '#64748b', '收据编号');
        $this->text($image, 80, 345, 24, $font, '#0f172a', $receiptNo);
        $this->text($image, 700, 310, 18, $font, '#64748b', '开具日期');
        $this->text($image, 700, 345, 24, $font, '#0f172a', $invoice->issued_at?->format('Y-m-d') ?: now()->format('Y-m-d'));

        // 金额区
        imagefilledrectangle($image, 80, 390, 1160, 550, imagecolorallocate($image, 239, 246, 255));
        imagerectangle($image, 80, 390, 1160, 550, imagecolorallocate($image, 219, 230, 245));
        $this->text($image, 112, 435, 18, $font, '#64748b', '实付金额');

        $amount = number_format((float) $invoice->amount, 2, '.', ',');
        $this->text($image, 112, 510, 56, $font, '#0f172a', 'CNY '.$amount);
        $this->text($image, 112, 538, 16, $font, '#64748b', '人民币 · 充值订单');

        imagefilledrectangle($image, 860, 420, 1120, 468, imagecolorallocate($image, 220, 252, 231));
        $this->text($image, 892, 450, 18, $font, '#15803d', '已开票');

        $y = 620;
        $y = $this->row($image, $font, $y, '付款方', $invoice->user?->username ?: '-');
        $y = $this->row($image, $font, $y, '订单号', $invoice->order?->order_no ?: '-');
        $y = $this->row($image, $font, $y, '充值内容', 'API 额度充值');
        $y = $this->row($image, $font, $y, '到账额度', number_format((float) ($invoice->order?->quota ?: 0)));
        $y = $this->row($image, $font, $y, '发票抬头', $invoice->title ?: '-');
        $y = $this->row($image, $font, $y, '税号', $invoice->tax_no ?: '-');
        $y = $this->row($image, $font, $y, '收票邮箱', $invoice->email ?: '-');
        $y = $this->row($image, $font, $y, '发票号码', $invoice->invoice_no ?: '-');
        $this->row($image, $font, $y, '开票时间', $invoice->issued_at?->format('Y-m-d H:i:s') ?: now()->format('Y-m-d H:i:s'));

        // 说明区
        imagefilledrectangle($image, 80, 1260, 1160, 1430, imagecolorallocate($image, 248, 250, 252));
        imagerectangle($image, 80, 1260, 1160, 1430, imagecolorallocate($image, 226, 232, 240));
        $this->text($image, 112, 1305, 18, $font, '#475569', '说明');
        $note = '本电子收据由系统根据充值订单和开票信息自动生成，作为付款凭证使用。如需税务发票，请以实际开票服务商出具的票据为准。';
        foreach ($this->wrapText($note, 17, $font, 1000) as $index => $line) {
            $this->text($image, 112, 1342 + $index * 28, 17, $font, '#64748b', $line);
        }

        $this->text($image, 80, 1580, 16, $font, '#94a3b8', $siteName.' · 电子收据');
        $this->text($image, 80, 1612, 14, $font, '#94a3b8', '此票据为系统生成凭证，不具备税务发票效力。');

        ob_start();
        imagejpeg($image, null, 92);
        $jpeg = ob_get_clean();
        imagedestroy($image);

        if (! is_string($jpeg) || $jpeg === '') {
            throw new RuntimeException('电子收据图片生成失败');
        }

        return $jpeg;
    }

    private function row($image, string $font, int $y, string $label, string $value): int
    {
        $this->text($image, 80, $y + 24, 18, $font, '#64748b', $label);
        $lines = $this->wrapText($value, 22, $font, 800);
        foreach ($lines as $index => $line) {
            $this->text($image, 300, $y + 24 + $index * 32, 22, $font, '#0f172a', $line);
        }

        $next = $y + max(1, count($lines)) * 32 + 26;
        imageline($image, 80, $next - 14, 1160, $next - 14, imagecolorallocate($image, 232, 240, 250));

        return $next;
    }

    private function text($image, int $x, int $y, int $size, string $font, string $color, string $text): void
    {
        $rgb = sscanf($color, '#%02x%02x%02x');
        $allocated = imagecolorallocate($image, (int) $rgb[0], (int) $rgb[1], (int) $rgb[2]);
        $result = @imagettftext($image, $size, 0, $x, $y, $allocated, $font, $text);
        if ($result === false) {
            throw new RuntimeException('电子收据字体加载失败，请确认 public/assets/simhei.ttf 存在且可读');
        }
    }

    /**
     * @return list<string>
     */
    private function wrapText(string $text, int $size, string $font, int $maxWidth): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['-'];
        }

        $characters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($characters === false) {
            $characters = str_split($text);
        }

        $lines = [];
        $line = '';
        foreach ($characters as $character) {
            $candidate = $line.$character;
            $box = @imagettfbbox($size, 0, $font, $candidate);
            if ($box === false) {
                throw new RuntimeException('电子收据字体无法解析，请更换 public/assets/simhei.ttf');
            }
            $width = abs($box[2] - $box[0]);
            if ($line !== '' && $width > $maxWidth) {
                $lines[] = $line;
                $line = $character;
            } else {
                $line = $candidate;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines ?: ['-'];
    }

    private function fontPath(): string
    {
        $candidates = [
            storage_path('fonts/simhei.ttf'),
            public_path('assets/simhei.ttf'),
            storage_path('fonts/NotoSansSC-Regular.otf'),
            public_path('assets/NotoSansSC-Regular.otf'),
            'C:\\Windows\\Fonts\\simhei.ttf',
            'C:\\Windows\\Fonts\\msyh.ttc',
            '/usr/share/fonts/truetype/wqy/wqy-zenhei.ttc',
            '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc',
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException('未找到中文字体，请将 simhei.ttf 放到 public/assets 或 storage/fonts 目录后重试');
    }

    /**
     * Windows 下 GD 无法打开包含中文的字体路径，例如 D:\项目\server\public\assets。
     * 遇到非 ASCII 路径时复制到 ASCII 临时目录再交给 imagettftext。
     */
    private function gdSafeFontPath(string $font): string
    {
        if (! preg_match('/[^\x20-\x7E]/', $font)) {
            return $font;
        }

        $directories = [
            sys_get_temp_dir(),
            getenv('WINDIR') ? getenv('WINDIR').'\\Temp' : null,
            '/tmp',
        ];

        foreach ($directories as $directory) {
            if (! $directory || ! is_dir($directory) || ! is_writable($directory)) {
                continue;
            }
            if (preg_match('/[^\x20-\x7E]/', $directory)) {
                continue;
            }

            $extension = pathinfo($font, PATHINFO_EXTENSION) ?: 'ttf';
            $target = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR
                .'zz-receipt-font-'.md5($font).'.'.$extension;

            if (! is_file($target) || filesize($target) !== filesize($font)) {
                if (! @copy($font, $target)) {
                    continue;
                }
            }

            return $target;
        }

        throw new RuntimeException('电子收据字体路径包含中文，且无法复制到临时目录，请把项目放到纯英文路径后重试');
    }

    private function jpegPdf(string $jpeg, int $width, int $height): string
    {
        $pageWidth = '595.28';
        $pageHeight = '841.89';
        $content = "q\n{$pageWidth} 0 0 {$pageHeight} 0 0 cm\n/Im0 Do\nQ\n";

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.$pageWidth.' '.$pageHeight.'] /Resources << /XObject << /Im0 5 0 R >> >> /Contents 4 0 R >>',
            4 => '<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream',
            5 => '<< /Type /XObject /Subtype /Image /Width '.$width.' /Height '.$height.' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($jpeg)." >>\nstream\n".$jpeg."\nendstream",
        ];

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$object."\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        for ($i = 1; $i <= 5; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";

        return $pdf;
    }
}
