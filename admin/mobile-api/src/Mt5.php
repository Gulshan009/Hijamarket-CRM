<?php
declare(strict_types=1);

namespace Api;

/**
 * Parallel reads from the MT5WebAPI bridge. The single-call helper apiGet() in
 * config.php is fine for one account, but the dashboard needs several accounts'
 * balance + PnL at once — issuing them sequentially (8s timeout each) is the
 * slowest part of the app. multiGet() fires them concurrently with curl_multi.
 */
final class Mt5
{
    /**
     * @param array<string,string> $paths  map of key => MT5 path (e.g. ['bal_777'=>'/api/account/777'])
     * @return array<string,array>          map of key => decoded JSON (empty array on error)
     */
    public static function multiGet(array $paths, int $timeout = 8): array
    {
        if (!$paths) return [];
        $base = rtrim(\API_URL, '/');
        $key  = defined('API_KEY') ? \API_KEY : '';

        $mh = curl_multi_init();
        $handles = [];
        foreach ($paths as $k => $path) {
            $ch = curl_init($base . $path);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_HTTPHEADER     => ['Accept: application/json', 'X-Api-Key: ' . $key],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$k] = $ch;
        }

        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 1.0);
        } while ($running && $status === CURLM_OK);

        $out = [];
        foreach ($handles as $k => $ch) {
            $body = curl_multi_getcontent($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $data = ($code >= 200 && $code < 300 && $body) ? json_decode($body, true) : null;
            $out[$k] = is_array($data) ? $data : [];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }
}
