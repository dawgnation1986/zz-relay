<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class Cors
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');
        $allowOrigin = $origin && $origin !== 'null' ? $origin : '*';

        $headers = [
            'Access-Control-Allow-Origin' => $allowOrigin,
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, x-api-key, anthropic-version, anthropic-beta, x-stainless-lang, x-stainless-package-version, x-stainless-os, x-stainless-arch, x-stainless-runtime, x-stainless-runtime-version, x-stainless-retry-count, x-stainless-timeout, openai-organization, openai-project, http-referer, x-title, *',
            'Access-Control-Max-Age' => '86400',
            'Access-Control-Expose-Headers' => 'Content-Type, X-Request-Id, X-Quota-Cost, X-Quota-Remaining, X-Token-Quota-Used, X-Token-Quota-Remaining, X-Billing-Source, X-Billing-Priority',
        ];

        if ($origin) {
            $headers['Vary'] = 'Origin';
        }

        if ($request->getMethod() === 'OPTIONS') {
            return response('', 204, $headers);
        }

        $response = $next($request);

        foreach ($headers as $key => $value) {
            $response->headers->set($key, $value);
        }

        return $response;
    }
}
