<?php
declare(strict_types=1);

if (!defined('STAFF_PANEL')) {
    exit('<font face=\'verdana\' size=\'2\' color=\'darkred\'><b>Error!</b> Direct initialization of this file is not allowed.</font>');
}

/**
 * Сетевая часть редактора торрентов (подключается из torrent_edit.php).
 *
 *  1) Проверка UDP-трекеров по BEP 15: connect-рукопожатие (доказывает, что трекер жив),
 *     затем scrape (сиды / личи / завершённые) или announce (список пиров).
 *     Все трекеры опрашиваются параллельно одним неблокирующим циклом.
 *  2) Magnet -> .torrent без внешних сервисов:
 *       DHT get_peers (BEP 5)  +  UDP-announce трекеров из tr=  +  пиры из x.pe
 *       -> TCP-подключение к пирам, BEP 10 extension handshake, ut_metadata (BEP 9).
 *     Info-словарь проверяется по хешу из magnet (SHA-1 для btih, SHA-256 для btmh).
 *
 * Защита от SSRF: сервер не обращается к адресам из закрытых/резервных диапазонов
 * (127/8, 10/8, 192.168/16, ::1 и т.д.), пока TE_NET_ALLOW_PRIVATE = false.
 * Адрес резолвится один раз, и соединение идёт именно на проверенный IP (нет DNS-rebinding).
 *
 * HTTP/HTTPS-трекеры проверяются через curl_multi (scrape по BEP 48, а если он недоступен — запрос announce
 * без info_hash: живой трекер отвечает bencode-ошибкой). Перенаправления отключены, IP закреплён (CURLOPT_RESOLVE).
 * Сбойные трекеры перепроверяются (te_probe_trackers), чтобы единичная потеря пакета не делала трекер «мёртвым».
 *
 * Ограничения: DHT работает только по IPv4.
 */

// ====================================================================
// BENCODE (минимальная самодостаточная реализация)
// ====================================================================

/** Декодирует значение, начиная с $pos; $pos сдвигается за прочитанное. */
function te_bdecode(string $s, int &$pos, int $depth = 0): mixed
{
    if ($depth > 32) {
        throw new RuntimeException(te_t('bencode_nesting_is_too_deep'));
    }
    $len = strlen($s);
    if ($pos >= $len) {
        throw new RuntimeException(te_t('bencode_unexpected_end_of_data'));
    }
    $c = $s[$pos];

    if ($c === 'i') {
        $end = strpos($s, 'e', $pos);
        if ($end === false) {
            throw new RuntimeException(te_t('bencode_unterminated_integer'));
        }
        $num = substr($s, $pos + 1, $end - $pos - 1);
        if (!preg_match('/^-?\d{1,18}$/', $num)) {
            throw new RuntimeException(te_t('bencode_invalid_integer'));
        }
        $pos = $end + 1;
        return (int) $num;
    }

    if ($c === 'l' || $c === 'd') {
        $pos++;
        $out = [];
        while (true) {
            if ($pos >= $len) {
                throw new RuntimeException(te_t('bencode_unterminated_container'));
            }
            if ($s[$pos] === 'e') {
                $pos++;
                return $out;
            }
            if ($c === 'l') {
                $out[] = te_bdecode($s, $pos, $depth + 1);
            } else {
                $key = te_bdecode($s, $pos, $depth + 1);
                if (!is_string($key)) {
                    throw new RuntimeException(te_t('bencode_dictionary_key_is_not_a'));
                }
                $out[$key] = te_bdecode($s, $pos, $depth + 1);
            }
        }
    }

    if ($c >= '0' && $c <= '9') {
        $colon = strpos($s, ':', $pos);
        if ($colon === false || $colon - $pos > 10) {
            throw new RuntimeException(te_t('bencode_invalid_string'));
        }
        $n = (int) substr($s, $pos, $colon - $pos);
        $pos = $colon + 1;
        if ($pos + $n > $len) {
            throw new RuntimeException(te_t('bencode_string_is_longer_than_the'));
        }
        $str = substr($s, $pos, $n);
        $pos += $n;
        return $str;
    }

    throw new RuntimeException(te_t('bencode_unknown_data_type'));
}

/** Декодирует всю строку целиком (хвост после значения — ошибка). */
function te_bdecode_full(string $s): mixed
{
    $pos = 0;
    $v = te_bdecode($s, $pos);
    if ($pos !== strlen($s)) {
        throw new RuntimeException(te_t('bencode_extra_data_after_the_value'));
    }
    return $v;
}

function te_bencode(mixed $v): string
{
    if (is_int($v)) {
        return 'i' . $v . 'e';
    }
    if (is_string($v)) {
        return strlen($v) . ':' . $v;
    }
    if (is_array($v)) {
        if (array_is_list($v)) {
            return 'l' . implode('', array_map('te_bencode', $v)) . 'e';
        }
        ksort($v, SORT_STRING);
        $out = 'd';
        foreach ($v as $k => $item) {
            $out .= te_bencode((string) $k) . te_bencode($item);
        }
        return $out . 'e';
    }
    throw new InvalidArgumentException(te_t('bencode_unsupported_type') . get_debug_type($v));
}

// ====================================================================
// СЕТЕВЫЕ ХЕЛПЕРЫ
// ====================================================================

function te_ip_is_public(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

function te_net_allowed(string $ip): bool
{
    return TE_NET_ALLOW_PRIVATE || te_ip_is_public($ip);
}

/** Имя -> список IP (сначала IPv4, потом IPv6). */
function te_resolve(string $host): array
{
    $host = trim($host, '[]');
    if ($host === '') {
        return [];
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return [$host];
    }
    $v4 = [];
    $v6 = [];
    foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $r) {
        if (isset($r['ip'])) {
            $v4[] = (string) $r['ip'];
        } elseif (isset($r['ipv6'])) {
            $v6[] = (string) $r['ipv6'];
        }
    }
    if (!$v4) {
        $v4 = @gethostbynamel($host) ?: [];
    }
    return array_values(array_unique([...$v4, ...$v6]));
}

/** Первый разрешённый IP хоста или null (+ причина). @return array{0:?string,1:string} */
function te_resolve_allowed(string $host): array
{
    $ips = te_resolve($host);
    if (!$ips) {
        return [null, te_t('dns_the_name_does_not_resolve')];
    }
    foreach ($ips as $ip) {
        if (te_net_allowed($ip)) {
            return [$ip, ''];
        }
    }
    return [null, te_t('address_in_a_private_range_blocked')];
}

function te_endpoint(string $proto, string $ip, int $port): string
{
    return $proto . '://' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port;
}

/**
 * Хеш для scrape/announce: v1 (20 байт) или усечённый SHA-256 v2 (первые 20 байт).
 *
 * @param array<int,string> $binaryHashes результат TorrentFile::getInfoHashes(true)
 */
function te_tracker_hash(array $binaryHashes): ?string
{
    if (isset($binaryHashes[1]) && strlen($binaryHashes[1]) === 20) {
        return $binaryHashes[1];
    }
    if (isset($binaryHashes[2]) && strlen($binaryHashes[2]) === 32) {
        return substr($binaryHashes[2], 0, 20);
    }
    return null;
}

// ====================================================================
// 1. UDP-ТРЕКЕРЫ (BEP 15)
// ====================================================================

function te_probe_result(string $url, string $status, string $msg = '', array $extra = []): array
{
    return $extra + [
        'url' => $url, 'status' => $status, 'message' => $msg,
        'ms' => null, 'seeders' => null, 'leechers' => null, 'completed' => null, 'peers' => [],
    ];
}

/**
 * Параллельная проверка UDP-трекеров.
 *
 * status: ok | timeout | error | blocked | skipped
 *   ok      — получен корректный ответ на connect (трекер жив);
 *   $hashes — если переданы, после connect выполняется scrape (или announce в режиме 'announce'),
 *             сбой этого шага не отменяет status=ok, но фиксируется в message.
 *
 * @param list<string> $urls   любые URL (не-udp помечаются skipped)
 * @param list<string> $hashes бинарные 20-байтные info hash (для scrape — до 70 штук)
 * @param 'scrape'|'announce' $mode
 * @return array<string,array> url => результат (порядок как во входном списке)
 */
function te_udp_probe_many(array $urls, array $hashes = [], string $mode = 'scrape', ?float $timeout = null, ?int $attempts = null): array
{
    $timeout  ??= (float) TE_UDP_TIMEOUT;
    $attempts ??= (int) TE_UDP_ATTEMPTS;
    $hashes     = array_slice(array_values($hashes), 0, 70);
    $urls       = array_values(array_unique($urls));

    $results = [];
    $jobs    = [];   // url => состояние
    $byId    = [];   // id ресурса => url
    $count   = 0;

    foreach ($urls as $url) {
        $p = parse_url($url);
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'udp') {
            $results[$url] = te_probe_result($url, 'skipped', te_t('not_udp_only_udp_trackers_are'));
            continue;
        }
        if (++$count > TE_UDP_MAX_TRACKERS) {
            $results[$url] = te_probe_result($url, 'skipped', te_t('limit_exceeded', TE_UDP_MAX_TRACKERS));
            continue;
        }
        $host = (string) ($p['host'] ?? '');
        $port = (int) ($p['port'] ?? 0);
        if ($host === '' || $port < 1 || $port > 65535) {
            $results[$url] = te_probe_result($url, 'error', te_t('the_url_has_no_host_or'));
            continue;
        }
        [$ip, $why] = te_resolve_allowed($host);
        if ($ip === null) {
            $results[$url] = te_probe_result($url, str_contains($why, 'SSRF') ? 'blocked' : 'error', $why);
            continue;
        }
        $sock = @stream_socket_client(te_endpoint('udp', $ip, $port), $errno, $errstr, 1.0);
        if (!is_resource($sock)) {
            $results[$url] = te_probe_result($url, 'error', te_t('socket') . ($errstr ?: te_t('could_not_open')));
            continue;
        }
        stream_set_blocking($sock, false);
        $jobs[$url] = ['sock' => $sock, 'phase' => 'connect', 'tx' => 0, 'tries' => 0, 'sent' => 0.0, 'conn' => '', 'ms' => null];
        $byId[get_resource_id($sock)] = $url;
    }

    $finish = static function (string $url, array $res) use (&$jobs, &$results, &$byId): void {
        if (isset($jobs[$url])) {
            $id = get_resource_id($jobs[$url]['sock']);
            @fclose($jobs[$url]['sock']);
            unset($jobs[$url], $byId[$id]);
        }
        $results[$url] = $res;
    };

    $send = static function (string $url) use (&$jobs, $hashes, $mode): void {
        $tx = random_int(0, 0xFFFFFFFF);
        $j  = $jobs[$url];
        if ($j['phase'] === 'connect') {
            $pkt = pack('J', 0x41727101980) . pack('NN', 0, $tx);
        } elseif ($mode === 'announce') {
            $pkt = $j['conn'] . pack('NN', 1, $tx)
                . ($hashes[0] ?? str_repeat("\0", 20))
                . '-TE0100-' . random_bytes(12)
                . pack('JJJ', 0, 1 << 30, 0)                       // downloaded, left, uploaded
                . pack('NNNN', 2, 0, random_int(0, 0xFFFFFFFF), 0xFFFFFFFF) // event=started, ip, key, num_want=-1
                . pack('n', 6881);
        } else {
            $pkt = $j['conn'] . pack('NN', 2, $tx) . implode('', $hashes);
        }
        @fwrite($j['sock'], $pkt);
        $jobs[$url]['tx']   = $tx;
        $jobs[$url]['sent'] = microtime(true);
        $jobs[$url]['tries']++;
    };

    $queryName = $mode === 'announce' ? 'announce' : 'scrape';
    $hard = microtime(true) + $timeout * $attempts * 2 + 1.0;

    while ($jobs && microtime(true) < $hard) {
        $now = microtime(true);

        // отправка / повтор / таймауты
        foreach (array_keys($jobs) as $url) {
            $j = $jobs[$url];
            if ($j['tries'] > 0 && $now - $j['sent'] < $timeout) {
                continue;
            }
            if ($j['tries'] >= $attempts) {
                $finish($url, $j['phase'] === 'connect'
                    ? te_probe_result($url, 'timeout', te_t('no_connect_reply_attempts', $attempts))
                    : te_probe_result($url, 'ok', te_t('connect_ok_no_reply', $queryName), ['ms' => $j['ms']]));
                continue;
            }
            $send($url);
        }
        if (!$jobs) {
            break;
        }

        $read = array_map(static fn(array $j) => $j['sock'], array_values($jobs));
        $w = $e = null;
        if (@stream_select($read, $w, $e, 0, 100000) === false) {
            usleep(100000);
            continue;
        }

        foreach ($read as $sock) {
            $url = $byId[get_resource_id($sock)] ?? null;
            if ($url === null || !isset($jobs[$url])) {
                continue;
            }
            $data = @fread($sock, 4096);
            if (!is_string($data) || strlen($data) < 8) {
                continue;
            }
            $a = unpack('Naction/Ntx', $data);
            $j = $jobs[$url];
            if ($a['tx'] !== $j['tx']) {
                continue;
            }

            if ($a['action'] === 3) { // error
                $msg = trim(preg_replace('/[^\x20-\x7e]/', '?', substr($data, 8)) ?? '');
                $finish($url, $j['phase'] === 'connect'
                    ? te_probe_result($url, 'error', te_t('the_tracker_returned_an_error') . $msg)
                    : te_probe_result($url, 'ok', te_t('connect_ok_unsupported', $queryName, $msg), ['ms' => $j['ms']]));
                continue;
            }

            if ($j['phase'] === 'connect') {
                if ($a['action'] !== 0 || strlen($data) < 16) {
                    continue;
                }
                $ms = (int) round((microtime(true) - $j['sent']) * 1000);
                if (!$hashes) {
                    $finish($url, te_probe_result($url, 'ok', 'connect OK', ['ms' => $ms]));
                    continue;
                }
                $jobs[$url]['conn']  = substr($data, 8, 8);
                $jobs[$url]['ms']    = $ms;
                $jobs[$url]['phase'] = 'query';
                $jobs[$url]['tries'] = 0;       // на следующей итерации уйдёт scrape/announce
                continue;
            }

            if ($mode === 'scrape' && $a['action'] === 2 && strlen($data) >= 20) {
                $s = unpack('Nseeders/Ncompleted/Nleechers', $data, 8);
                $finish($url, te_probe_result($url, 'ok', 'connect + scrape OK', ['ms' => $j['ms']] + $s));
            } elseif ($mode === 'announce' && $a['action'] === 1 && strlen($data) >= 20) {
                $s = unpack('Ninterval/Nleechers/Nseeders', $data, 8);
                $peers = [];
                for ($o = 20; $o + 6 <= strlen($data) && count($peers) < 200; $o += 6) {
                    $ip   = (string) inet_ntop(substr($data, $o, 4));
                    $port = unpack('n', $data, $o + 4)[1];
                    if ($port > 0 && te_net_allowed($ip)) {
                        $peers[] = [$ip, $port];
                    }
                }
                $finish($url, te_probe_result($url, 'ok', 'connect + announce OK', [
                    'ms' => $j['ms'], 'seeders' => $s['seeders'], 'leechers' => $s['leechers'], 'peers' => $peers,
                ]));
            }
        }
    }

    foreach (array_keys($jobs) as $url) {
        $j = $jobs[$url];
        $finish($url, $j['phase'] === 'connect'
            ? te_probe_result($url, 'timeout', te_t('no_reply_to_connect'))
            : te_probe_result($url, 'ok', te_t('connect_ok_no_reply', $queryName), ['ms' => $j['ms']]));
    }

    $ordered = [];
    foreach ($urls as $url) {
        $ordered[$url] = $results[$url];
    }
    return $ordered;
}

// ====================================================================
// 1b. HTTP/HTTPS-ТРЕКЕРЫ И ОБЩАЯ ПРОВЕРКА С ПЕРЕПРОВЕРКОЙ
// ====================================================================

/** URL scrape (BEP 48) из announce-URL или null, если путь не оканчивается на /announce*. */
function te_http_scrape_url(string $url, string $binHash): ?string
{
    $p = parse_url($url);
    if (!is_array($p) || empty($p['scheme']) || empty($p['host'])
        || !preg_match('~^(.*/)announce([^/]*)$~', (string) ($p['path'] ?? ''), $m)) {
        return null;
    }
    $q = (isset($p['query']) && $p['query'] !== '' ? $p['query'] . '&' : '') . 'info_hash=' . rawurlencode($binHash);

    return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '')
        . $m[1] . 'scrape' . $m[2] . '?' . $q;
}

/**
 * Параллельные GET-запросы. Без редиректов; IP закреплён; тело ограничено 64 КБ.
 *
 * @param array<string,array{url:string,host:string,port:int,ip:string}> $reqs
 * @return array<string,array{errno:int,error:string,code:int,body:string,ms:int}>
 */
function te_http_fetch_many(array $reqs, float $timeout): array
{
    $mh   = curl_multi_init();
    $hs   = [];     // key => handle
    $ids  = [];     // spl_object_id => key
    $bufs = [];
    foreach ($reqs as $k => $r) {
        $ch = curl_init($r['url']);
        $bufs[$k] = '';
        $opts = [
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_TIMEOUT_MS      => (int) ($timeout * 2000),
            CURLOPT_USERAGENT       => 'Torrent-Editor/1.0',
            CURLOPT_ENCODING        => '',
            CURLOPT_HTTPHEADER      => ['Accept: */*'],
            CURLOPT_WRITEFUNCTION   => static function ($c, string $d) use (&$bufs, $k): int {
                $bufs[$k] .= $d;
                return strlen($bufs[$k]) > 65536 ? 0 : strlen($d);
            },
        ];
        if (!filter_var(trim($r['host'], '[]'), FILTER_VALIDATE_IP)) {
            $ip = str_contains($r['ip'], ':') ? '[' . $r['ip'] . ']' : $r['ip'];
            $opts[CURLOPT_RESOLVE] = [strtolower($r['host']) . ':' . $r['port'] . ':' . $ip];
        }
        curl_setopt_array($ch, $opts);
        curl_multi_add_handle($mh, $ch);
        $hs[$k] = $ch;
        $ids[spl_object_id($ch)] = $k;
    }

    $codes    = [];
    $deadline = microtime(true) + $timeout * 2 + 2;
    do {
        $st = curl_multi_exec($mh, $running);
        while (($info = curl_multi_info_read($mh)) !== false) {
            $codes[$ids[spl_object_id($info['handle'])] ?? ''] = (int) $info['result'];
        }
        if ($running > 0) {
            curl_multi_select($mh, 0.2);
        }
    } while ($running > 0 && $st === CURLM_OK && microtime(true) < $deadline);

    $out = [];
    foreach ($hs as $k => $ch) {
        $errno = $codes[$k] ?? 28;   // не завершился к дедлайну — считаем таймаутом
        $out[$k] = [
            'errno' => $errno,
            'error' => $errno !== 0 ? curl_strerror($errno) : '',
            'code'  => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'body'  => $bufs[$k],
            'ms'    => (int) round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000),
        ];
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);

    return $out;
}

/**
 * Разбор ответа HTTP-трекера.
 *   ok      — ответ в формате bencode (в т.ч. «failure reason»: трекер жив);
 *   unknown — сервер отвечает, но не как трекер (HTTP-ошибка, не bencode, проблема TLS): не считаем мёртвым;
 *   timeout / error — нет ответа / соединение не удалось.
 *
 * @return array{0:string,1:string,2:array}
 */
function te_http_classify(array $r, string $hash): array
{
    $e = $r['errno'];
    if ($e === 28) {
        return ['timeout', te_t('no_reply_timeout'), []];
    }
    if ($e === 7) {
        return ['error', te_t('connection_refused'), []];
    }
    if ($e === 6) {
        return ['error', te_t('dns_the_name_does_not_resolve'), []];
    }
    if ($e !== 0 && $e !== 23) {
        $tls = [35, 51, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];
        return [in_array($e, $tls, true) ? 'unknown' : 'error', ($r['error'] ?: 'curl ' . $e) . ($e === 35 || in_array($e, $tls, true) ? ' (TLS)' : ''), []];
    }

    $d = null;
    if ($r['body'] !== '') {
        try {
            $pos = 0;
            $d   = te_bdecode($r['body'], $pos);
        } catch (Throwable) {
            $d = null;
        }
    }
    if (is_array($d)) {
        $extra = ['ms' => $r['ms']];
        $msg   = 'HTTP ' . $r['code'];
        if (isset($d['failure reason']) && is_string($d['failure reason'])) {
            $msg = te_t('the_tracker_replied') . mb_substr(preg_replace('/[^\x20-\x7e]/', '?', $d['failure reason']), 0, 120);
        } elseif (isset($d['files']) && is_array($d['files']) && $d['files']) {
            $f = $hash !== '' && isset($d['files'][$hash]) ? $d['files'][$hash] : reset($d['files']);
            if (is_array($f)) {
                $extra += [
                    'seeders'   => isset($f['complete']) ? (int) $f['complete'] : null,
                    'leechers'  => isset($f['incomplete']) ? (int) $f['incomplete'] : null,
                    'completed' => isset($f['downloaded']) ? (int) $f['downloaded'] : null,
                ];
                $msg = 'scrape OK';
            }
        }
        return ['ok', $msg, $extra];
    }

    return ['unknown', te_t($r['body'] === '' ? 'http_empty_reply' : 'http_not_tracker', (int) $r['code']), ['ms' => $r['ms']]];
}

/**
 * Проверка HTTP/HTTPS-трекеров. Если есть хеш и URL похож на …/announce — делается scrape;
 * иначе (или если scrape не поддержан) — запрос announce без info_hash.
 *
 * @param list<string> $urls
 * @param list<string> $hashes бинарные 20-байтные хеши (используется первый)
 * @return array<string,array>
 */
function te_http_probe_many(array $urls, array $hashes = [], ?float $timeout = null): array
{
    $timeout ??= (float) TE_HTTP_TIMEOUT;
    $hash     = (string) ($hashes[0] ?? '');
    $urls     = array_values(array_unique($urls));
    $results  = [];
    $reqs     = [];
    $kinds    = [];

    if (!function_exists('curl_multi_init')) {
        foreach ($urls as $u) {
            $results[$u] = te_probe_result($u, 'skipped', te_t('the_curl_extension_is_missing_on'));
        }
        return $results;
    }

    $n = 0;
    foreach ($urls as $url) {
        $p      = parse_url($url);
        $scheme = is_array($p) ? strtolower((string) ($p['scheme'] ?? '')) : '';
        if (!in_array($scheme, ['http', 'https'], true) || empty($p['host'])) {
            $results[$url] = te_probe_result($url, 'error', te_t('invalid_http_s_url'));
            continue;
        }
        if (++$n > TE_HTTP_MAX_TRACKERS) {
            $results[$url] = te_probe_result($url, 'skipped', te_t('limit_exceeded', TE_HTTP_MAX_TRACKERS));
            continue;
        }
        $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        [$ip, $why] = te_resolve_allowed((string) $p['host']);
        if ($ip === null) {
            $results[$url] = te_probe_result($url, str_contains($why, 'SSRF') ? 'blocked' : 'error', $why);
            continue;
        }
        $base         = ['host' => (string) $p['host'], 'port' => $port, 'ip' => $ip];
        $scrape       = $hash !== '' ? te_http_scrape_url($url, $hash) : null;
        $kinds[$url]  = $scrape !== null ? 'scrape' : 'bare';
        $reqs[$url]   = $base + ['url' => $scrape ?? $url];
    }

    $first   = $reqs ? te_http_fetch_many($reqs, $timeout) : [];
    $second  = [];
    $classed = [];
    foreach ($first as $url => $r) {
        $classed[$url] = te_http_classify($r, $hash);
        if ($classed[$url][0] === 'unknown' && $kinds[$url] === 'scrape' && $r['errno'] === 0) {
            $second[$url] = ['url' => $url] + $reqs[$url];   // scrape не поддержан — пробуем голый announce
        }
    }
    if ($second) {
        foreach (te_http_fetch_many($second, $timeout) as $url => $r) {
            $c = te_http_classify($r, '');
            if ($c[0] === 'ok') {
                $c[1] = te_t('scrape_is_not_supported') . $c[1];
                $classed[$url] = $c;
            }
        }
    }
    foreach ($classed as $url => [$status, $msg, $extra]) {
        $results[$url] = te_probe_result($url, $status, $msg, $extra);
    }

    $ordered = [];
    foreach ($urls as $u) {
        $ordered[$u] = $results[$u];
    }
    return $ordered;
}

/**
 * Проверка трекеров любых поддерживаемых схем (udp / http / https) с перепроверкой сбойных.
 * Трекер получает статус timeout/error только если не ответил во всех $retries+1 проходах.
 *
 * status: ok | unknown | timeout | error | blocked | skipped
 *
 * @param list<string> $urls
 * @param list<string> $hashes бинарные 20-байтные info hash (для scrape)
 * @return array<string,array> url => результат (порядок входного списка)
 */
function te_probe_trackers(array $urls, array $hashes = [], int $retries = 0): array
{
    $urls = array_values(array_unique($urls));
    $fixed = [];
    $udp = $http = [];
    foreach ($urls as $u) {
        $sch = strtolower((string) parse_url($u, PHP_URL_SCHEME));
        if ($sch === 'udp') {
            $udp[] = $u;
        } elseif ($sch === 'http' || $sch === 'https') {
            $http[] = $u;
        } else {
            $fixed[$u] = te_probe_result($u, 'skipped', te_t('scheme_is_not_supported_udp_http'));
        }
    }

    $run = static function (array $udp, array $http, bool $again) use ($hashes): array {
        $r = [];
        if ($udp) {
            $r += te_udp_probe_many($udp, $hashes, 'scrape', $again ? 3.0 : null, $again ? 3 : null);
        }
        if ($http) {
            $r += te_http_probe_many($http, $hashes, $again ? (float) TE_HTTP_TIMEOUT * 1.5 : null);
        }
        return $r;
    };

    $res = $run($udp, $http, false);
    foreach ($res as $u => $r) {
        $res[$u]['rounds'] = 1;
    }
    for ($i = 1; $i <= $retries; $i++) {
        $failed = array_keys(array_filter($res, static fn(array $r): bool => in_array($r['status'], ['timeout', 'error'], true)));
        if (!$failed) {
            break;
        }
        usleep(400000);
        $u2 = $h2 = [];
        foreach ($failed as $u) {
            if (strtolower((string) parse_url((string) $u, PHP_URL_SCHEME)) === 'udp') {
                $u2[] = (string) $u;
            } else {
                $h2[] = (string) $u;
            }
        }
        foreach ($run($u2, $h2, true) as $u => $r) {
            $r['rounds'] = $i + 1;
            $r['message'] = in_array($r['status'], ['ok', 'unknown'], true)
                ? te_t('replied_on_the_re_check') . $r['message']
                : trim($r['message'] . ' ' . te_t('checked_n_times', $i + 1));
            $res[$u] = $r;
        }
    }

    $out = [];
    foreach ($urls as $u) {
        $out[$u] = $fixed[$u] ?? $res[$u];
    }
    return $out;
}

// ====================================================================
// 2. MAGNET -> .torrent
// ====================================================================

function te_base32_decode(string $s): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split(strtoupper($s)) as $ch) {
        $p = strpos($alphabet, $ch);
        if ($p === false) {
            throw new RuntimeException(te_t('invalid_base32_in_the_magnet_link'));
        }
        $bits .= str_pad(decbin($p), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

/**
 * @return array{v1:?string,v2:?string,name:?string,trackers:list<string>,peers:list<array{0:string,1:int}>}
 */
function te_parse_magnet(string $uri): array
{
    $uri = trim($uri);
    if (!preg_match('~^magnet:\?(.+)$~is', $uri, $m)) {
        throw new RuntimeException(te_t('this_is_not_a_magnet_link'));
    }
    $params = [];
    foreach (explode('&', $m[1]) as $pair) {
        if ($pair === '') {
            continue;
        }
        [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
        $params[strtolower(urldecode($k))][] = urldecode($v);
    }

    $v1 = $v2 = null;
    foreach ($params['xt'] ?? [] as $xt) {
        if (preg_match('/^urn:btih:([0-9a-f]{40})$/i', $xt, $mm)) {
            $v1 ??= hex2bin($mm[1]);
        } elseif (preg_match('/^urn:btih:([a-z2-7]{32})$/i', $xt, $mm)) {
            $v1 ??= te_base32_decode($mm[1]);
        } elseif (preg_match('/^urn:btmh:1220([0-9a-f]{64})$/i', $xt, $mm)) {
            $v2 ??= hex2bin($mm[1]);
        }
    }
    if ($v1 === null && $v2 === null) {
        throw new RuntimeException(te_t('the_magnet_link_has_no_info'));
    }

    $trackers = [];
    foreach ($params['tr'] ?? [] as $tr) {
        $tr = trim($tr);
        if (te_valid_url($tr, ['http', 'https', 'udp'])) {
            $trackers[] = $tr;
        }
    }

    $peers = [];
    foreach ($params['x.pe'] ?? [] as $pe) {
        if (preg_match('/^([^:\[\]]+):(\d{1,5})$/', trim($pe), $mm) && (int) $mm[2] > 0 && (int) $mm[2] < 65536) {
            [$ip] = te_resolve_allowed($mm[1]);
            if ($ip !== null && !str_contains($ip, ':')) {
                $peers[] = [$ip, (int) $mm[2]];
            }
        }
    }

    return [
        'v1' => $v1, 'v2' => $v2,
        'name' => isset($params['dn'][0]) && $params['dn'][0] !== '' ? $params['dn'][0] : null,
        'trackers' => array_values(array_unique($trackers)),
        'peers' => $peers,
    ];
}

/** Собирает .torrent вокруг ТОЧНЫХ байтов info (иначе изменится info hash). */
function te_build_torrent(string $infoRaw, array $trackers, string $createdBy = 'Torrent Editor (magnet)'): string
{
    $parts = [];
    if ($trackers) {
        $parts['announce'] = te_bencode($trackers[0]);
        $parts['announce-list'] = te_bencode(array_map(static fn(string $u): array => [$u], $trackers));
    }
    $parts['created by']    = te_bencode($createdBy);
    $parts['creation date'] = te_bencode(time());
    $parts['info']          = $infoRaw;
    ksort($parts, SORT_STRING);

    $out = 'd';
    foreach ($parts as $k => $v) {
        $out .= te_bencode((string) $k) . $v;
    }
    return $out . 'e';
}

/** Итеративный get_peers по DHT (BEP 5), только IPv4. */
final class TeDhtLookup
{
    private $sock = null;
    private string $myId;
    private bool $started = false;
    private int $tid = 0;
    /** @var array<string,array{ip:string,port:int,dist:string,state:int}> state: 0 новый, 1 отправлен, 2 ответил, 3 мёртв */
    private array $cands = [];
    /** @var array<string,array{0:string,1:float}> */
    private array $pending = [];
    /** @var array<string,true> */
    private array $peers = [];
    /** @var list<array{0:string,1:int}> */
    private array $fresh = [];
    /** @var list<string> дистанции ответивших узлов (K ближайших) */
    private array $closest = [];

    public int $sent = 0;
    public int $replied = 0;
    public int $found = 0;

    public function __construct(private string $ih)
    {
        $this->myId = random_bytes(20);
        $s = @stream_socket_server('udp://0.0.0.0:0', $en, $es, STREAM_SERVER_BIND);
        if (is_resource($s)) {
            stream_set_blocking($s, false);
            $this->sock = $s;
        }
    }

    public function __destruct()
    {
        if (is_resource($this->sock)) {
            @fclose($this->sock);
        }
    }

    private function start(): void
    {
        $this->started = true;
        foreach (TE_DHT_BOOTSTRAP as $hp) {
            [$host, $port] = array_pad(explode(':', $hp, 2), 2, '6881');
            foreach (array_slice(@gethostbynamel($host) ?: [], 0, 2) as $ip) {
                $this->addCand($ip, (int) $port, str_repeat("\xff", 20));
            }
        }
    }

    private function addCand(string $ip, int $port, string $dist): void
    {
        $key = $ip . ':' . $port;
        if (isset($this->cands[$key]) || count($this->cands) > 3000 || $port < 1 || !te_net_allowed($ip)) {
            return;
        }
        $this->cands[$key] = ['ip' => $ip, 'port' => $port, 'dist' => $dist, 'state' => 0];
    }

    private function threshold(): ?string
    {
        return count($this->closest) >= 16 ? $this->closest[15] : null;
    }

    private function nextCandidate(): ?string
    {
        $best = null;
        $bestDist = null;
        $limit = $this->threshold();
        foreach ($this->cands as $key => $c) {
            if ($c['state'] !== 0 || ($limit !== null && strcmp($c['dist'], $limit) >= 0)) {
                continue;
            }
            if ($bestDist === null || strcmp($c['dist'], $bestDist) < 0) {
                $best = $key;
                $bestDist = $c['dist'];
            }
        }
        return $best;
    }

    public function exhausted(): bool
    {
        return $this->sock === null || ($this->started && !$this->pending && $this->nextCandidate() === null);
    }

    /** @return list<array{0:string,1:int}> */
    public function takeNewPeers(): array
    {
        $out = $this->fresh;
        $this->fresh = [];
        return $out;
    }

    public function run(float $until, int $stopAfter = 10): void
    {
        if ($this->sock === null) {
            return;
        }
        if (!$this->started) {
            $this->start();
        }
        while (microtime(true) < $until && count($this->fresh) < $stopAfter) {
            $now = microtime(true);
            foreach ($this->pending as $t => [$key, $ts]) {
                if ($now - $ts > 2.0) {
                    $this->cands[$key]['state'] = 3;
                    unset($this->pending[$t]);
                }
            }
            while (count($this->pending) < 10 && ($key = $this->nextCandidate()) !== null) {
                $this->query($key);
            }
            if (!$this->pending && $this->nextCandidate() === null) {
                return;
            }
            $r = [$this->sock];
            $w = $e = null;
            if (@stream_select($r, $w, $e, 0, 100000) > 0) {
                $this->receive();
            }
        }
    }

    private function query(string $key): void
    {
        $tid = pack('n', $this->tid++ & 0xFFFF);
        $pkt = te_bencode([
            't' => $tid, 'y' => 'q', 'q' => 'get_peers',
            'a' => ['id' => $this->myId, 'info_hash' => $this->ih],
        ]);
        $c = $this->cands[$key];
        $this->cands[$key]['state'] = 1;
        @stream_socket_sendto($this->sock, $pkt, 0, $c['ip'] . ':' . $c['port']);
        $this->pending[$tid] = [$key, microtime(true)];
        $this->sent++;
    }

    private function receive(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $pkt = @stream_socket_recvfrom($this->sock, 4096, 0, $from);
            if (!is_string($pkt) || $pkt === '') {
                return;
            }
            try {
                $pos = 0;
                $m = te_bdecode($pkt, $pos);
            } catch (Throwable) {
                continue;
            }
            if (!is_array($m) || ($m['y'] ?? '') !== 'r' || !isset($m['t']) || !is_array($m['r'] ?? null)) {
                continue;
            }
            $t = (string) $m['t'];
            if (!isset($this->pending[$t])) {
                continue;
            }
            [$key] = $this->pending[$t];
            unset($this->pending[$t]);
            $r = $m['r'];
            $this->cands[$key]['state'] = 2;
            $this->replied++;

            if (is_string($r['id'] ?? null) && strlen($r['id']) === 20) {
                $dist = $r['id'] ^ $this->ih;
                $this->cands[$key]['dist'] = $dist;
                $this->closest[] = $dist;
                sort($this->closest, SORT_STRING);
                $this->closest = array_slice($this->closest, 0, 16);
            }

            foreach (is_array($r['values'] ?? null) ? $r['values'] : [] as $v) {
                if (!is_string($v) || strlen($v) !== 6) {
                    continue;
                }
                $ip   = (string) inet_ntop(substr($v, 0, 4));
                $port = unpack('n', $v, 4)[1];
                $pk   = $ip . ':' . $port;
                if ($port > 0 && te_net_allowed($ip) && !isset($this->peers[$pk])) {
                    $this->peers[$pk] = true;
                    $this->fresh[]    = [$ip, $port];
                    $this->found++;
                }
            }

            $n = is_string($r['nodes'] ?? null) ? $r['nodes'] : '';
            for ($o = 0; $o + 26 <= strlen($n); $o += 26) {
                $this->addCand(
                    (string) inet_ntop(substr($n, $o + 20, 4)),
                    unpack('n', $n, $o + 24)[1],
                    substr($n, $o, 20) ^ $this->ih
                );
            }
        }
    }
}

/** Загрузка info-словаря у пиров: BEP 3 handshake + BEP 10 + BEP 9 (ut_metadata). */
final class TeMetaFetcher
{
    private const CONNECT_TIMEOUT = 4.0;
    private const PEER_TIMEOUT    = 15.0;
    private const PIECE           = 16384;

    private array $queue = [];
    private array $seen  = [];
    private array $jobs  = [];
    private ?string $result = null;

    public int $tried = 0;
    public int $connected = 0;
    public int $offered = 0;
    /** @var array<string,int> */
    public array $fail = [];

    /** @param string $expect «сырой» хеш info (20 байт SHA-1 или 32 байта SHA-256) */
    public function __construct(
        private string $ih,
        private string $expect,
        private string $algo,
        private int $parallel = 12,
    ) {
    }

    public function result(): ?string
    {
        return $this->result;
    }

    public function busy(): bool
    {
        return $this->jobs || $this->queue;
    }

    /** @param list<array{0:string,1:int}> $peers */
    public function addPeers(array $peers): void
    {
        foreach ($peers as [$ip, $port]) {
            $k = $ip . ':' . $port;
            if (!isset($this->seen[$k]) && te_net_allowed($ip)) {
                $this->seen[$k] = true;
                $this->queue[]  = [$ip, (int) $port];
            }
        }
    }

    private function start(): void
    {
        [$ip, $port] = array_shift($this->queue);
        $s = @stream_socket_client(te_endpoint('tcp', $ip, $port), $en, $es, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        if (!is_resource($s)) {
            $this->fail['connect'] = ($this->fail['connect'] ?? 0) + 1;
            return;
        }
        stream_set_blocking($s, false);
        $this->tried++;
        $this->jobs[get_resource_id($s)] = [
            'sock' => $s, 'state' => 'connecting', 'start' => microtime(true), 'rbuf' => '',
            'ut' => 0, 'size' => 0, 'n' => 0, 'pieces' => [],
        ];
    }

    private function drop(int $id, string $reason): void
    {
        $this->fail[$reason] = ($this->fail[$reason] ?? 0) + 1;
        if (isset($this->jobs[$id])) {
            @fclose($this->jobs[$id]['sock']);
            unset($this->jobs[$id]);
        }
    }

    private function closeAll(): void
    {
        foreach ($this->jobs as $j) {
            @fclose($j['sock']);
        }
        $this->jobs = [];
    }

    public function run(float $until): void
    {
        while ($this->result === null && microtime(true) < $until) {
            while (count($this->jobs) < $this->parallel && $this->queue) {
                $this->start();
            }
            if (!$this->jobs) {
                return;
            }

            $r = $w = [];
            foreach ($this->jobs as $j) {
                $r[] = $j['sock'];
                if ($j['state'] === 'connecting') {
                    $w[] = $j['sock'];
                }
            }
            $e = null;
            if (@stream_select($r, $w, $e, 0, 150000) === false) {
                usleep(100000);
            }

            foreach ($w as $s) {
                $id = get_resource_id($s);
                if (($this->jobs[$id]['state'] ?? '') === 'connecting') {
                    $this->hello($id);
                }
            }
            foreach ($r as $s) {
                $id = get_resource_id($s);
                if (!isset($this->jobs[$id]) || $this->jobs[$id]['state'] === 'connecting') {
                    continue;
                }
                $d = @fread($s, 65536);
                if ($d === false || ($d === '' && feof($s))) {
                    $this->drop($id, te_t('connection_closed_by_the_peer'));
                    continue;
                }
                if ($d !== '') {
                    $this->jobs[$id]['rbuf'] .= $d;
                    $this->process($id);
                    if ($this->result !== null) {
                        break;
                    }
                }
            }

            $now = microtime(true);
            foreach ($this->jobs as $id => $j) {
                if ($j['state'] === 'connecting' && $now - $j['start'] > self::CONNECT_TIMEOUT) {
                    $this->drop($id, te_t('connection_timeout'));
                } elseif ($now - $j['start'] > self::PEER_TIMEOUT) {
                    $this->drop($id, te_t('exchange_timeout'));
                }
            }
        }
        if ($this->result !== null) {
            $this->closeAll();
        }
    }

    private function write(int $id, string $data): bool
    {
        $n = @fwrite($this->jobs[$id]['sock'], $data);
        if ($n !== strlen($data)) {
            $this->drop($id, te_t('write_error'));
            return false;
        }
        return true;
    }

    private function hello(int $id): void
    {
        $ext = te_bencode(['m' => ['ut_metadata' => 1], 'v' => 'TorrentEditor']);
        $pkt = "\x13BitTorrent protocol" . "\0\0\0\0\0\x10\0\0" . $this->ih . '-TE0100-' . random_bytes(12)
            . pack('N', 2 + strlen($ext)) . "\x14\x00" . $ext;
        if ($this->write($id, $pkt)) {
            $this->jobs[$id]['state'] = 'hs';
        }
    }

    private function process(int $id): void
    {
        $j = $this->jobs[$id];
        $b = $j['rbuf'];

        if ($j['state'] === 'hs') {
            if (strlen($b) < 68) {
                return;
            }
            if ($b[0] !== "\x13" || substr($b, 1, 19) !== 'BitTorrent protocol' || substr($b, 28, 20) !== $this->ih) {
                $this->drop($id, te_t('invalid_handshake'));
                return;
            }
            if ((ord($b[25]) & 0x10) === 0) {
                $this->drop($id, te_t('peer_without_the_extension_protocol'));
                return;
            }
            $b = substr($b, 68);
            $this->jobs[$id]['state'] = 'ext';
            $this->connected++;
        }

        while (strlen($b) >= 4) {
            $len = unpack('N', $b)[1];
            if ($len > 1048576) {
                $this->drop($id, te_t('message_is_too_large'));
                return;
            }
            if (strlen($b) < 4 + $len) {
                break;
            }
            $msg = substr($b, 4, $len);
            $b   = substr($b, 4 + $len);
            if ($len < 2 || ord($msg[0]) !== 20) {
                continue; // keep-alive и обычные сообщения протокола нам не нужны
            }
            $this->jobs[$id]['rbuf'] = $b;
            if (!$this->onExt($id, ord($msg[1]), substr($msg, 2))) {
                return;
            }
        }
        $this->jobs[$id]['rbuf'] = $b;
    }

    /** false — задание закрыто или метаданные получены. */
    private function onExt(int $id, int $extId, string $payload): bool
    {
        try {
            if ($extId === 0) {
                $d = te_bdecode_full($payload);
                $ut   = is_array($d) && is_array($d['m'] ?? null) ? ($d['m']['ut_metadata'] ?? 0) : 0;
                $size = is_array($d) ? ($d['metadata_size'] ?? 0) : 0;
                if (!is_int($ut) || $ut < 1 || $ut > 255 || !is_int($size) || $size < 1) {
                    $this->drop($id, te_t('the_peer_does_not_provide_metadata'));
                    return false;
                }
                if ($size > TE_MAX_UPLOAD) {
                    $this->drop($id, te_t('metadata_is_too_large'));
                    return false;
                }
                $n = intdiv($size + self::PIECE - 1, self::PIECE);
                $this->jobs[$id]['ut'] = $ut;
                $this->jobs[$id]['size'] = $size;
                $this->jobs[$id]['n'] = $n;
                $this->offered++;
                $req = '';
                for ($i = 0; $i < $n; $i++) {
                    $p = te_bencode(['msg_type' => 0, 'piece' => $i]);
                    $req .= pack('N', 2 + strlen($p)) . "\x14" . chr($ut) . $p;
                }
                return $this->write($id, $req);
            }

            if ($extId === 1 && $this->jobs[$id]['ut'] > 0) {
                $pos = 0;
                $d = te_bdecode($payload, $pos);
                $type = is_array($d) ? ($d['msg_type'] ?? -1) : -1;
                if ($type === 2) {
                    $this->drop($id, te_t('the_peer_rejected_the_request'));
                    return false;
                }
                if ($type !== 1) {
                    return true;
                }
                $j = $this->jobs[$id];
                $i = $d['piece'] ?? -1;
                $chunk = substr($payload, $pos);
                if (!is_int($i) || $i < 0 || $i >= $j['n']) {
                    $this->drop($id, te_t('invalid_piece_number'));
                    return false;
                }
                $want = $i === $j['n'] - 1 ? $j['size'] - self::PIECE * ($j['n'] - 1) : self::PIECE;
                if (strlen($chunk) !== $want) {
                    $this->drop($id, te_t('invalid_piece_size'));
                    return false;
                }
                $this->jobs[$id]['pieces'][$i] = $chunk;
                if (count($this->jobs[$id]['pieces']) === $j['n']) {
                    $pieces = $this->jobs[$id]['pieces'];
                    ksort($pieces);
                    $info = implode('', $pieces);
                    if (hash($this->algo, $info, true) === $this->expect) {
                        $this->result = $info;
                        return false;
                    }
                    $this->drop($id, te_t('metadata_does_not_match_the_hash'));
                    return false;
                }
            }
        } catch (Throwable) {
            $this->drop($id, te_t('protocol_error'));
            return false;
        }
        return true;
    }
}

/**
 * Получает .torrent по magnet-ссылке.
 *
 * @return array{raw:string,name:string,stats:string}
 * @throws RuntimeException с диагностикой, если метаданные получить не удалось
 */
function te_magnet_fetch(string $uri, ?float $budget = null): array
{
    $mg       = te_parse_magnet($uri);
    $budget ??= (float) TE_MAGNET_TIMEOUT;
    $start    = microtime(true);
    $deadline = $start + $budget;

    $lookup = $mg['v1'] ?? substr((string) $mg['v2'], 0, 20);
    [$algo, $expect] = $mg['v1'] !== null ? ['sha1', $mg['v1']] : ['sha256', (string) $mg['v2']];

    $fetcher = new TeMetaFetcher($lookup, $expect, $algo);
    $fetcher->addPeers($mg['peers']);

    // 1) UDP-announce на трекеры из magnet — быстрый источник пиров
    $trkOk = $trkPeers = 0;
    $udp = array_values(array_filter($mg['trackers'], static fn(string $u): bool => stripos($u, 'udp://') === 0));
    if ($udp) {
        foreach (te_udp_probe_many(array_slice($udp, 0, 8), [$lookup], 'announce', 2.5, 1) as $r) {
            if ($r['status'] === 'ok') {
                $trkOk++;
                $trkPeers += count($r['peers']);
                $fetcher->addPeers($r['peers']);
            }
        }
    }

    // 2) DHT + подключение к найденным пирам
    $dht = new TeDhtLookup($lookup);
    while (microtime(true) < $deadline && $fetcher->result() === null) {
        $fetcher->run(min($deadline, microtime(true) + 3.0));
        if ($fetcher->result() !== null) {
            break;
        }
        $dht->run(min($deadline, microtime(true) + 3.0), 10);
        $fetcher->addPeers($dht->takeNewPeers());
        if ($dht->exhausted() && !$fetcher->busy()) {
            break;
        }
    }

    $secs  = number_format(microtime(true) - $start, 1, '.', '');
    $stats = te_t('udp_trackers_d_d_replied_peers', $trkOk, count($udp), $trkPeers, $dht->sent, $dht->replied, $dht->found)
        . te_t('connections_d_handshakes_d_providing_metadata', $fetcher->tried, $fetcher->connected, $fetcher->offered, $secs);

    $info = $fetcher->result();
    if ($info === null) {
        $reasons = [];
        arsort($fetcher->fail);
        foreach (array_slice($fetcher->fail, 0, 4, true) as $why => $n) {
            $reasons[] = $why . ' ×' . $n;
        }
        throw new RuntimeException(
            te_t('could_not_get_the_metadata') . $stats
            . ($reasons ? te_t('reasons_for_failures') . implode(', ', $reasons) : '')
            . te_t('there_may_be_no_seeds_the')
        );
    }

    try {
        $d = te_bdecode_full($info);
    } catch (Throwable) {
        $d = null;
    }
    if (!is_array($d)) {
        throw new RuntimeException(te_t('a_corrupted_info_dictionary_was_received'));
    }
    $name = $d['name.utf-8'] ?? $d['name'] ?? $mg['name'] ?? 'magnet';

    return [
        'raw'   => te_build_torrent($info, $mg['trackers']),
        'name'  => is_string($name) && $name !== '' ? $name : 'magnet',
        'stats' => $stats,
    ];
}
