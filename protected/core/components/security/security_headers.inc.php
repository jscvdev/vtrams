<?php

/**
 * HTTP security headers (OWASP Secure Headers, RFC 6797 HSTS, CSP3).
 *
 * script-src does not allow 'unsafe-inline' or 'unsafe-eval'. First-party
 * inline scripts must carry a matching nonce via vtrams_csp_nonce_attr().
 */

if (!function_exists('vtrams_csp_nonce')) {
    function vtrams_csp_nonce(): string
    {
        if (empty($GLOBALS['vtrams_csp_nonce']) || !is_string($GLOBALS['vtrams_csp_nonce'])) {
            $GLOBALS['vtrams_csp_nonce'] = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        }

        return $GLOBALS['vtrams_csp_nonce'];
    }
}

if (!function_exists('vtrams_csp_nonce_attr')) {
    function vtrams_csp_nonce_attr(): string
    {
        return 'nonce="' . htmlspecialchars(vtrams_csp_nonce(), ENT_QUOTES, 'UTF-8') . '"';
    }
}

if (!function_exists('vtrams_request_is_https')) {
    function vtrams_request_is_https(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }

        $port = (int) ($_SERVER['SERVER_PORT'] ?? 0);
        if ($port === 443) {
            return true;
        }

        $forwarded = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));

        return $forwarded === 'https';
    }
}

if (!function_exists('vtrams_content_security_policy')) {
    function vtrams_content_security_policy(): string
    {
        $nonce = vtrams_csp_nonce();
        $directives = [
            "default-src 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            "frame-ancestors 'self'",
            "form-action 'self'",
            // No 'unsafe-inline' or 'unsafe-eval' (CSP3 / OWASP).
            "script-src 'self' 'nonce-{$nonce}' https://ajax.googleapis.com https://cdn.jsdelivr.net",
            // Event-handler attributes are not covered by element nonces.
            "script-src-attr 'none'",
            "style-src 'self' 'unsafe-inline' https://unpkg.com https://cdnjs.cloudflare.com",
            "img-src 'self' data:",
            "font-src 'self' data: https://cdnjs.cloudflare.com https://unpkg.com",
            "connect-src 'self'",
            "frame-src 'self'",
            "worker-src 'self'",
        ];

        if (vtrams_request_is_https()) {
            $directives[] = 'upgrade-insecure-requests';
        }

        return implode('; ', $directives);
    }
}

if (!function_exists('vtrams_send_security_headers')) {
    function vtrams_send_security_headers(): void
    {
        if (!empty($GLOBALS['vtrams_security_headers_sent'])) {
            return;
        }

        if (headers_sent()) {
            return;
        }

        $GLOBALS['vtrams_security_headers_sent'] = true;

        if (vtrams_request_is_https()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains', true);
        }

        header('Content-Security-Policy: ' . vtrams_content_security_policy(), true);
        header('X-Content-Type-Options: nosniff', true);
        header('Referrer-Policy: strict-origin-when-cross-origin', true);
        header('X-Frame-Options: SAMEORIGIN', true);
    }
}

vtrams_send_security_headers();
