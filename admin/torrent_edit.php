<?php
declare(strict_types=1);

if (!defined('STAFF_PANEL')) {
    exit('<font face=\'verdana\' size=\'2\' color=\'darkred\'><b>Error!</b> Direct initialization of this file is not allowed.</font>');
}

// Языковой файл: $lang->load('t_edit') -> $lang->t_edit['ключ']
$lang->load('t_edit');

/**
 * Перевод по ключу из $lang->t_edit. Подстановки через sprintf: te_t('key', $a, $b).
 * Если ключа нет — возвращается сам ключ (чтобы пропажа была заметна).
 */
function te_t(string $key, string|int|float ...$args): string
{
    global $lang;
    $table = $lang->t_edit;
    $str   = (string) ($table[$key] ?? $key);
    return $args ? vsprintf($str, $args) : $str;
}

/** Строки для JavaScript (ключи с префиксом js_). */
function te_js_lang(): array
{
    global $lang;
    $out = [];
    foreach ((array) $lang->t_edit as $k => $v) {
        if (str_starts_with((string) $k, 'js_')) {
            $out[$k] = $v;
        }
    }
    return $out;
}

/**
 * Админка: редактор .torrent файлов (стиль st-ui.css / Bootstrap 5.3).
 * Движок: библиотека arokettu/torrent-file 5.x (PHP 8.1+).
 *
 * Установка:   composer require arokettu/torrent-file
 * Что умеет:   announce / announce-list (тиры), url-list, httpseeds, comment, created by,
 *              creation date, private, имя раздачи, пути файлов (только v1-торренты),
 *              показ info hash v1/v2 и magnet-ссылки, контроль «хеш изменился».
 */

use Arokettu\Bencode\Bencode;
use Arokettu\Bencode\Bencode\Collection;
use Arokettu\Torrent\MetaVersion;
use Arokettu\Torrent\TorrentFile;
use Arokettu\Torrent\TorrentFile\V2\File as V2File;


// ====================================================================
// НАСТРОЙКИ
// ====================================================================
const TE_MAX_UPLOAD = 5 * 1024 * 1024;                  // макс. размер .torrent, байт
const TE_SKIP_AUTH  = false;                            // true — только для локальных тестов!
const TE_STANDALONE = false;                            // true — страница сама выводит <html>, без stdhead()/stdfoot()
const TE_AUTOLOAD   = __DIR__ . '/../vendor/autoload.php'; // composer autoload
const TE_VERSION    = 'v4.0 · Torrent Editor';

// --- Сеть (модуль torrent_edit_net.php) ---
const TE_NET_ALLOW_PRIVATE = false;   // true — разрешить запросы к локальным/частным IP. Только для тестов: открывает SSRF!
const TE_UDP_TIMEOUT       = 3.0;     // сек. ожидания ответа UDP-трекера на одну попытку
const TE_UDP_ATTEMPTS      = 2;       // попыток на каждый шаг протокола (connect / scrape)
const TE_UDP_MAX_TRACKERS  = 40;      // макс. UDP-трекеров за одну проверку
const TE_HTTP_TIMEOUT       = 5.0;     // сек. на HTTP/HTTPS-запрос к трекеру (соединение; общий лимит вдвое больше)
const TE_HTTP_MAX_TRACKERS = 40;      // макс. HTTP/HTTPS-трекеров за одну проверку
const TE_PROBE_RETRIES     = 1;       // сколько раз перепроверять сбойные трекеры (прежде чем считать их мёртвыми)
const TE_MAGNET_TIMEOUT    = 30;      // сек. на получение метаданных по одной magnet-ссылке
const TE_DHT_BOOTSTRAP     = ['router.bittorrent.com:6881', 'dht.transmissionbt.com:6881', 'router.utorrent.com:6881', 'dht.libtorrent.org:25401'];

// --- Пакетная обработка ---
const TE_BATCH_MAX_FILES   = 100;                // макс. торрентов в пакете
const TE_BATCH_MAX_TOTAL   = 64 * 1024 * 1024;   // макс. суммарный размер пакета, байт (учтите post_max_size в php.ini)

/**
 * Состояние редактора хранится во временном файле, а не в PHP-сессии.
 * Ссылка на состояние передаётся только в скрытом поле формы.
 */
function te_state_dir(): string
{
    $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'torrent_editor_state';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException(te_t('could_not_create_the_editor_temporary'));
    }
    return $dir;
}

function te_state_path(string $token): string
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        throw new RuntimeException(te_t('invalid_editor_identifier'));
    }
    return te_state_dir() . DIRECTORY_SEPARATOR . $token . '.json';
}

function te_state_save(string $token, array $state): void
{
    // Удаляем старые временные состояния (старше двух часов).
    $dir = te_state_dir();
    foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $oldFile) {
        if (is_file($oldFile) && @filemtime($oldFile) !== false && filemtime($oldFile) < time() - 7200) {
            @unlink($oldFile);
        }
    }

    $state['updated_at'] = time();
    $json = json_encode([
        'raw'       => base64_encode((string) ($state['raw'] ?? '')),
        'file'      => (string) ($state['file'] ?? 'edited.torrent'),
        'orig_hash' => $state['orig_hash'] ?? [],
        'csrf'      => (string) ($state['csrf'] ?? ''),
        'batch'     => (string) ($state['batch'] ?? ''),
        'item'      => (int) ($state['item'] ?? 0),
        'updated_at'=> $state['updated_at'],
    ], JSON_THROW_ON_ERROR);
    if (file_put_contents(te_state_path($token), $json, LOCK_EX) === false) {
        throw new RuntimeException(te_t('could_not_save_the_editor_temporary'));
    }
}

function te_state_load(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $path = te_state_path($token);
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data) || time() - (int) ($data['updated_at'] ?? 0) > 7200) {
        @unlink($path);
        return null;
    }
    $raw = base64_decode((string) ($data['raw'] ?? ''), true);
    if ($raw === false || $raw === '') {
        @unlink($path);
        return null;
    }
    return [
        'raw'       => $raw,
        'file'      => (string) ($data['file'] ?? 'edited.torrent'),
        'orig_hash' => is_array($data['orig_hash'] ?? null) ? $data['orig_hash'] : [],
        'csrf'      => (string) ($data['csrf'] ?? ''),
        'batch'     => (string) ($data['batch'] ?? ''),
        'item'      => (int) ($data['item'] ?? 0),
    ];
}

function te_state_delete(string $token): void
{
    if (preg_match('/^[a-f0-9]{64}$/', $token)) {
        $path = te_state_path($token);
        if (is_file($path)) {
            @unlink($path);
        }
    }
}


require_once TE_AUTOLOAD;
require_once __DIR__ . '/torrent_edit_net.php';

/**
 * ПОДПРАВЬТЕ под движок вашего трекера (по умолчанию — TBDev-подобный $CURUSER['class']).
 * Если функция вернёт false, страница отдаст 403.
 */


// ====================================================================
// ХЕЛПЕРЫ
// ====================================================================
function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fmt_bytes(int|float|string $bytes): string
{
    $b = (float) $bytes;
    foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $unit) {
        if ($b < 1024 || $unit === 'TB') {
            return ($unit === 'B' ? (string) (int) $b : number_format($b, 2, '.', '')) . ' ' . $unit;
        }
        $b /= 1024;
    }
    return '';
}

function fmt_hash(string $hash): string
{
    return trim(chunk_split($hash, 8, ' '));
}

function safe_download_name(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1f"<>:*?|]+/u', '', $name) ?? '';
    $name = trim($name);
    if ($name === '' || $name === '.torrent') {
        $name = 'edited.torrent';
    }
    if (!str_ends_with(strtolower($name), '.torrent')) {
        $name .= '.torrent';
    }
    return $name;
}

/** Многострочный текст -> список непустых уникальных строк. */
function te_split_lines(string $s): array
{
    $out = [];
    foreach (preg_split('/\R/', $s) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '') {
            $out[] = $line;
        }
    }
    return array_values(array_unique($out));
}

function te_valid_url(string $url, array $schemes): bool
{
    $p = parse_url($url);
    return is_array($p)
        && in_array(strtolower((string) ($p['scheme'] ?? '')), $schemes, true)
        && (string) ($p['host'] ?? '') !== '';
}

function te_version_label(array $versions): string
{
    return match ($versions) {
        [1]     => 'v1',
        [2]     => 'v2',
        [1, 2]  => 'Hybrid v1 + v2',
        default => '—',
    };
}

// ====================================================================
// РАБОТА С ТОРРЕНТОМ
// ====================================================================

/** Плоский список файлов: [index (v1) | null, path, length]. Pad-файлы пропускаются. */
function te_files(TorrentFile $t): array
{
    $out = [];

    if ($t->v1() !== null) {
        foreach ($t->v1()->getFiles() as $index => $f) {
            $out[] = ['index' => (int) $index, 'path' => implode('/', $f->path), 'length' => $f->length];
        }
    } elseif ($t->v2() !== null) {
        foreach (new RecursiveIteratorIterator($t->v2()->getFileTree()) as $f) {
            if ($f instanceof V2File) {
                $out[] = ['index' => null, 'path' => implode('/', $f->path), 'length' => $f->length];
            }
        }
    }

    return $out;
}

/** Сводка по структуре торрента. Бросает исключение, если файл битый. */
function te_info(TorrentFile $t): array
{
    $versions = array_map(static fn(MetaVersion $v): int => $v->value, $t->getMetadataVersions());
    if (!$versions) {
        throw new RuntimeException(te_t('the_torrent_has_no_v1_v2'));
    }

    $isDir  = $t->v1()?->isDirectory() ?? $t->v2()?->isDirectory() ?? false;
    $v1only = $versions === [1];
    $files  = te_files($t);

    try {
        $pl    = $t->getRawData()['info']['piece length'] ?? null;
        $piece = is_int($pl) ? $pl : null;
    } catch (Throwable) {
        $piece = null;
    }

    return [
        'versions'   => $versions,
        'is_dir'     => $isDir,
        'v1_only'    => $v1only,
        'edit_name'  => $isDir || $v1only,   // у v2/hybrid однофайлового имя связано с деревом файлов
        'edit_paths' => $v1only && $isDir,   // у v2/hybrid пути зашиты в file tree и piece layers
        'files'      => $files,
        'total'      => (int) array_sum(array_column($files, 'length')),
        'piece'      => $piece,
        'signed'     => $t->isSigned(),
    ];
}

function form_from_torrent(TorrentFile $t, array $info): array
{
    $ts    = $t->getCreationDate();
    $tiers = array_map(
        static fn(array $tier): string => implode("\n", $tier),
        $t->getAnnounceList()->toArray()
    );

    $paths = [];
    foreach ($info['files'] as $f) {
        if ($f['index'] !== null) {
            $paths[$f['index']] = $f['path'];
        }
    }

    return [
        'filename'   => 'edited.torrent',
        'announce'   => $t->getAnnounce() ?? '',
        'tiers'      => $tiers ?: [''],
        'url_list'   => implode("\n", $t->getUrlList()->toArray()),
        'httpseeds'  => implode("\n", $t->getHttpSeeds()->toArray()),
        'created'    => $ts !== null ? $ts->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s') : '',
        'created_by' => $t->getCreatedBy() ?? '',
        'comment'    => $t->getComment() ?? '',
        'private'    => $t->isPrivate() ? 1 : 0,
        'name'       => $t->getName() ?? '',
        'files'      => $paths,
    ];
}

function form_from_post(): array
{
    $strList = static function (mixed $v): array {
        $out = [];
        if (is_array($v)) {
            foreach ($v as $item) {
                $out[] = is_scalar($item) ? (string) $item : '';
            }
        }
        return $out;
    };

    $files = [];
    if (is_array($_POST['files'] ?? null)) {
        foreach ($_POST['files'] as $k => $v) {
            if (is_scalar($v)) {
                $files[(int) $k] = (string) $v;
            }
        }
    }

    return [
        'filename'   => (string) ($_POST['filename'] ?? 'edited.torrent'),
        'announce'   => trim((string) ($_POST['announce'] ?? '')),
        'tiers'      => $strList($_POST['tiers'] ?? []) ?: [''],
        'url_list'   => (string) ($_POST['url_list'] ?? ''),
        'httpseeds'  => (string) ($_POST['httpseeds'] ?? ''),
        'created'    => trim((string) ($_POST['created'] ?? '')),
        'created_by' => (string) ($_POST['created_by'] ?? ''),
        'comment'    => (string) ($_POST['comment'] ?? ''),
        'private'    => (int) ($_POST['private'] ?? 0),
        'name'       => (string) ($_POST['name'] ?? ''),
        'files'      => $files,
    ];
}

/**
 * Библиотека не умеет менять пути файлов — правим v1 info-словарь вручную.
 * Только для v1-only торрентов (в v2/hybrid пути привязаны к file tree).
 *
 * @param array<int,string> $changedPaths index => 'dir/file.ext'
 */
function te_raw_patch(TorrentFile $t, array $changedPaths): TorrentFile
{
    $arr = Bencode::decode(
        $t->storeToString(),
        listType: Collection::ARRAY,
        dictType: Collection::ARRAY,
    );

    // legacy-ключ: если есть, клиенты (libtorrent) берут имя оттуда
    if (isset($arr['info']['name.utf-8'], $arr['info']['name'])) {
        $arr['info']['name.utf-8'] = $arr['info']['name'];
    }

    foreach ($changedPaths as $i => $path) {
        if (!isset($arr['info']['files'][$i])) {
            throw new RuntimeException(te_t('file_not_found_in_info_files', $i + 1));
        }
        $parts = explode('/', $path);
        $arr['info']['files'][$i]['path'] = $parts;
        if (isset($arr['info']['files'][$i]['path.utf-8'])) {
            $arr['info']['files'][$i]['path.utf-8'] = $parts;
        }
    }

    return TorrentFile::loadFromString(Bencode::encode($arr));
}

/**
 * Проверяет форму и применяет изменения.
 * Возвращает [список ошибок, торрент]. Торрент может быть новым объектом.
 *
 * @return array{0: list<string>, 1: TorrentFile}
 */
function apply_changes(TorrentFile $t, array $f, array $info): array
{
    $errors = [];

    // --- Трекеры
    $announce = $f['announce'];
    if ($announce !== '' && !te_valid_url($announce, ['http', 'https', 'udp'])) {
        $errors[] = te_t('invalid_primary_announce') . $announce;
    }

    $tiers = [];
    foreach ($f['tiers'] as $tierText) {
        $urls = te_split_lines($tierText);
        foreach ($urls as $url) {
            if (!te_valid_url($url, ['http', 'https', 'udp'])) {
                $errors[] = te_t('invalid_tracker_url') . $url;
            }
        }
        if ($urls) {
            $tiers[] = $urls;
        }
    }

    // --- Веб-сиды
    $urlList   = te_split_lines($f['url_list']);
    $httpSeeds = te_split_lines($f['httpseeds']);
    foreach ([...$urlList, ...$httpSeeds] as $url) {
        if (!te_valid_url($url, ['http', 'https'])) {
            $errors[] = te_t('invalid_web_seed_url') . $url;
        }
    }

    // --- Дата
    $created = null;
    if ($f['created'] !== '') {
        $utc = new DateTimeZone('UTC');
        $d   = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $f['created'], $utc)
            ?: DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $f['created'], $utc);
        if ($d === false) {
            $errors[] = te_t('invalid_creation_date');
        } else {
            $created = $d->getTimestamp();
        }
    }

    // --- Info-поля (меняют info hash)
    if (!in_array($f['private'], [0, 1], true)) {
        $errors[] = te_t('invalid_private_value');
    }
    $privChanged = in_array($f['private'], [0, 1], true) && ($f['private'] === 1) !== $t->isPrivate();

    $nameChanged = false;
    if ($info['edit_name']) {
        $name = $f['name'];
        if (trim($name) === '') {
            $errors[] = te_t('the_release_name_cannot_be_empty');
        } elseif (str_contains($name, '/') || str_contains($name, "\0")) {
            $errors[] = te_t('the_release_name_must_not_contain');
        } else {
            $nameChanged = $name !== ($t->getName() ?? '');
        }
    }

    // --- Пути файлов (только v1-директории)
    $changedPaths = [];
    if ($info['edit_paths']) {
        $all = [];
        foreach ($info['files'] as $file) {
            $i    = (int) $file['index'];
            $path = str_replace('\\', '/', trim($f['files'][$i] ?? $file['path']));
            $ok   = true;

            foreach (explode('/', $path) as $part) {
                if ($part === '' || $part === '.' || $part === '..' || str_contains($part, "\0")) {
                    $errors[] = te_t('invalid_file_path', $i + 1, $path);
                    $ok = false;
                    break;
                }
            }

            if ($ok && isset($all[$path])) {
                $errors[] = te_t('duplicate_path') . $path;
            }
            $all[$path] = true;

            if ($ok && $path !== $file['path']) {
                $changedPaths[$i] = $path;
            }
        }
    }

    if (($privChanged || $nameChanged || $changedPaths) && $info['signed']) {
        $errors[] = te_t('the_torrent_is_signed_name_private');
    }

    if ($errors) {
        return [$errors, $t];
    }

    // --- Применяем
    try {
        $t->setAnnounce($announce !== '' ? $announce : null);

        if ($tiers !== $t->getAnnounceList()->toArray()) {
            $t->setAnnounceList($tiers);
        }
        if ($urlList !== $t->getUrlList()->toArray()) {
            $t->setUrlList($urlList);
        }
        if ($httpSeeds !== $t->getHttpSeeds()->toArray()) {
            $t->setHttpSeeds($httpSeeds);
        }

        $t->setCreationDate($created);
        $t->setCreatedBy($f['created_by'] !== '' ? $f['created_by'] : null);
        $t->setComment($f['comment'] !== '' ? $f['comment'] : null);

        // info-поля трогаем только если реально изменились — иначе хеш не меняется
        if ($privChanged) {
            $t->setPrivate($f['private'] === 1);
        }
        if ($nameChanged) {
            $t->setName($f['name']);
        }
        if ($info['v1_only'] && ($nameChanged || $changedPaths)) {
            $t = te_raw_patch($t, $changedPaths);
        }
    } catch (Throwable $e) {
        return [[te_t('could_not_apply_the_changes') . $e->getMessage()], $t];
    }

    return [[], $t];
}

// ====================================================================
// MAGNET / ПАКЕТЫ: ХЕЛПЕРЫ
// ====================================================================

/** Отдаёт JSON и завершает скрипт (для fetch-запросов страницы). */
function te_json(array $data): never
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Сбрасывает буферы вывода перед отдачей файла. */
function te_clean_output(): void
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
}

/** Защита от CSV-инъекции (формулы в Excel). */
function te_csv_safe(string $v): string
{
    return $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : $v;
}

/** Нормализует $_FILES[$field] для одиночной и множественной загрузки. */
function te_uploaded_files(string $field): array
{
    $f = $_FILES[$field] ?? null;
    if (!is_array($f)) {
        return [];
    }
    $names = (array) ($f['name'] ?? []);
    $out   = [];
    foreach (array_keys($names) as $i) {
        $err = (int) ((array) $f['error'])[$i];
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $out[] = [
            'name'  => (string) $names[$i],
            'tmp'   => (string) ((array) $f['tmp_name'])[$i],
            'size'  => (int) ((array) $f['size'])[$i],
            'error' => $err,
        ];
    }
    return $out;
}

/** Все уникальные трекеры торрента (announce + announce-list). */
function te_trackers_of(TorrentFile $t): array
{
    $all = $t->getAnnounce() ? [$t->getAnnounce()] : [];
    foreach ($t->getAnnounceList()->toArray() as $tier) {
        foreach ($tier as $u) {
            $all[] = $u;
        }
    }
    return array_values(array_unique($all));
}

/**
 * Открывает торрент в редакторе: создаёт временное состояние.
 *
 * @return array{0:string,1:array} [token, state]
 */
function te_open_editor(string $raw, string $fileName, string $batchToken = '', int $itemId = 0): array
{
    $t = TorrentFile::loadFromString($raw);
    te_info($t);
    $token = bin2hex(random_bytes(32));
    $state = [
        'raw'       => $raw,
        'file'      => safe_download_name($fileName),
        'orig_hash' => $t->getInfoHashes(),
        'csrf'      => bin2hex(random_bytes(32)),
        'batch'     => $batchToken,
        'item'      => $itemId,
    ];
    te_state_save($token, $state);
    return [$token, $state];
}

// --------------------------------------------------------------------
// Пакет: хранилище (метаданные в batch_<token>.json, торренты в batch_<token>_<id>.bin)
// --------------------------------------------------------------------
function te_batch_path(string $token, ?int $id = null): string
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        throw new RuntimeException(te_t('invalid_batch_identifier'));
    }
    return te_state_dir() . DIRECTORY_SEPARATOR . 'batch_' . $token . ($id === null ? '.json' : '_' . $id . '.bin');
}

function te_batch_new(): array
{
    return [bin2hex(random_bytes(32)), ['csrf' => bin2hex(random_bytes(32)), 'next_id' => 1, 'items' => []]];
}

function te_batch_delete(string $token): void
{
    if (preg_match('/^[a-f0-9]{64}$/', $token)) {
        foreach (glob(te_state_dir() . DIRECTORY_SEPARATOR . 'batch_' . $token . '*') ?: [] as $f) {
            @unlink($f);
        }
    }
}

function te_batch_load(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token) || !is_file(te_batch_path($token))) {
        return null;
    }
    $b = json_decode((string) file_get_contents(te_batch_path($token)), true);
    if (!is_array($b) || !is_array($b['items'] ?? null) || time() - (int) ($b['updated_at'] ?? 0) > 7200) {
        te_batch_delete($token);
        return null;
    }
    return $b;
}

function te_batch_save(string $token, array $b): void
{
    $b['updated_at'] = time();
    if (file_put_contents(te_batch_path($token), json_encode($b, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
        throw new RuntimeException(te_t('could_not_save_the_batch_state'));
    }
    foreach ($b['items'] as $it) {
        @touch(te_batch_path($token, (int) $it['id'])); // чтобы уборщик не удалил файлы живого пакета
    }
}

function te_batch_raw(string $token, int $id): ?string
{
    $p = te_batch_path($token, $id);
    return is_file($p) ? (string) file_get_contents($p) : null;
}

/** Добавляет торрент в пакет (проверяет формат, лимиты и дубликаты по info hash). */
function te_batch_add(string $token, array &$b, string $raw, string $name): array
{
    if (count($b['items']) >= TE_BATCH_MAX_FILES) {
        throw new RuntimeException(te_t('batch_limit_reached', TE_BATCH_MAX_FILES));
    }
    $total = strlen($raw);
    foreach ($b['items'] as $it) {
        $total += (int) $it['bytes'];
    }
    if ($total > TE_BATCH_MAX_TOTAL) {
        throw new RuntimeException(te_t('batch_total_size_exceeded', fmt_bytes(TE_BATCH_MAX_TOTAL)));
    }

    $t      = TorrentFile::loadFromString($raw);
    $info   = te_info($t);
    $hashes = $t->getInfoHashes();
    foreach ($b['items'] as $it) {
        if ($it['hash'] === $hashes || $it['orig_hash'] === $hashes) {
            throw new RuntimeException(te_t('batch_duplicate', $it['name']));
        }
    }

    $id = (int) $b['next_id']++;
    if (file_put_contents(te_batch_path($token, $id), $raw, LOCK_EX) === false) {
        throw new RuntimeException(te_t('could_not_save_the_file_to'));
    }
    $item = [
        'id' => $id, 'name' => safe_download_name($name), 'orig_hash' => $hashes, 'hash' => $hashes,
        'status' => 'new', 'msg' => '', 'bytes' => strlen($raw), 'size' => $info['total'],
        'files' => count($info['files']), 'fmt' => te_version_label($info['versions']),
        'trackers' => count(te_trackers_of($t)), 'private' => $t->isPrivate(), 'signed' => $info['signed'],
    ];
    $b['items'][] = $item;
    return $item;
}

/** Загруженные файлы -> пакет. @return list<string> ошибки по отдельным файлам */
function te_batch_add_uploads(string $token, array &$b, array $files): array
{
    $errs = [];
    foreach ($files as $f) {
        $label = safe_download_name($f['name']);
        if ($f['error'] !== UPLOAD_ERR_OK) {
            $errs[] = te_t('upload_error_code', $label, $f['error']);
        } elseif ($f['size'] > TE_MAX_UPLOAD) {
            $errs[] = te_t('upload_file_too_big', $label);
        } else {
            try {
                te_batch_add($token, $b, (string) file_get_contents($f['tmp']), $f['name']);
            } catch (Throwable $e) {
                $errs[] = $label . ': ' . $e->getMessage();
            }
        }
    }
    return $errs;
}

/** Записывает новую версию торрента в элемент пакета и обновляет его сводку. */
function te_batch_put(string $token, array &$b, int $id, string $raw, ?string $name = null): void
{
    foreach ($b['items'] as $k => $it) {
        if ((int) $it['id'] !== $id) {
            continue;
        }
        $t    = TorrentFile::loadFromString($raw);
        $info = te_info($t);
        if (file_put_contents(te_batch_path($token, $id), $raw, LOCK_EX) === false) {
            throw new RuntimeException(te_t('could_not_write_the_file_to'));
        }
        $b['items'][$k] = array_merge($it, [
            'name' => $name !== null ? safe_download_name($name) : $it['name'],
            'hash' => $t->getInfoHashes(), 'bytes' => strlen($raw), 'size' => $info['total'],
            'files' => count($info['files']), 'fmt' => te_version_label($info['versions']),
            'trackers' => count(te_trackers_of($t)), 'private' => $t->isPrivate(), 'signed' => $info['signed'],
        ]);
        return;
    }
    throw new RuntimeException(te_t('batch_item_not_found'));
}

/** url => сколько выбранных торрентов его используют. */
function te_batch_trackers(string $token, array $b, array $ids): array
{
    $map = [];
    foreach ($b['items'] as $it) {
        if (!in_array((int) $it['id'], $ids, true)) {
            continue;
        }
        $raw = te_batch_raw($token, (int) $it['id']);
        if ($raw === null) {
            continue;
        }
        try {
            foreach (te_trackers_of(TorrentFile::loadFromString($raw)) as $u) {
                $map[$u] = ($map[$u] ?? 0) + 1;
            }
        } catch (Throwable) {
        }
    }
    return $map;
}

// --------------------------------------------------------------------
// Пакет: операции
// --------------------------------------------------------------------
function te_batch_ops_from_post(): array
{
    $pick = static function (string $k, array $allowed, string $def): string {
        $v = $_POST[$k] ?? $def;
        return is_string($v) && in_array($v, $allowed, true) ? $v : $def;
    };
    return [
        'trk_mode'     => $pick('trk_mode', ['keep', 'replace', 'add', 'remove', 'find'], 'keep'),
        'trk_list'     => te_split_lines((string) ($_POST['trk_list'] ?? '')),
        'trk_separate' => !empty($_POST['trk_separate']),
        'trk_find'     => (string) ($_POST['trk_find'] ?? ''),
        'trk_repl'     => (string) ($_POST['trk_repl'] ?? ''),
        'prune_dead'   => !empty($_POST['prune_dead']),
        'comment_mode' => $pick('comment_mode', ['keep', 'set', 'clear'], 'keep'),
        'comment'      => (string) ($_POST['comment'] ?? ''),
        'by_mode'      => $pick('by_mode', ['keep', 'set', 'clear'], 'keep'),
        'by'           => (string) ($_POST['by'] ?? ''),
        'date_mode'    => $pick('date_mode', ['keep', 'now', 'clear'], 'keep'),
        'clear_seeds'  => !empty($_POST['clear_seeds']),
        'private'      => $pick('private', ['keep', 'on', 'off'], 'keep'),
    ];
}

/** @return list<string> */
function te_batch_ops_validate(array $o): array
{
    $e = [];
    if (in_array($o['trk_mode'], ['replace', 'add'], true)) {
        if (!$o['trk_list']) {
            $e[] = te_t('specify_tracker_list', te_t($o['trk_mode'] === 'add' ? 'op_add' : 'op_replace'));
        }
        foreach ($o['trk_list'] as $u) {
            if (!te_valid_url($u, ['http', 'https', 'udp'])) {
                $e[] = te_t('invalid_tracker_url') . $u;
            }
        }
    }
    if ($o['trk_mode'] === 'remove' && !$o['trk_list']) {
        $e[] = te_t('specify_which_trackers_to_remove_exact');
    }
    if ($o['trk_mode'] === 'find' && $o['trk_find'] === '') {
        $e[] = te_t('specify_what_to_search_for_in');
    }
    return $e;
}

function te_url_matches(string $url, array $patterns): bool
{
    foreach ($patterns as $p) {
        if ($url === $p || (str_contains($p, '*') && fnmatch($p, $url, FNM_CASEFOLD))) {
            return true;
        }
    }
    return false;
}

/**
 * Применяет операции к одному торренту.
 *
 * @param list<string> $dead трекеры, которые надо удалить как недоступные
 * @return array{0:TorrentFile,1:list<string>,2:bool} [торрент, заметки, были ли изменения]
 */
function te_batch_apply_one(TorrentFile $t, array $ops, array $dead): array
{
    $info    = te_info($t);
    $notes   = [];
    $changed = false;

    $announce     = $t->getAnnounce();
    $tiers        = $t->getAnnounceList()->toArray();
    $origAnnounce = $announce;
    $origTiers    = $tiers;
    $flat = static fn(?string $a, array $ts): array => array_values(array_unique(array_filter([$a, ...array_merge([], ...$ts)])));
    $list = $ops['trk_list'];

    switch ($ops['trk_mode']) {
        case 'replace':
            $announce = $list[0] ?? null;
            $tiers = $ops['trk_separate']
                ? array_map(static fn(string $u): array => [$u], $list)
                : ($list ? [$list] : []);
            break;
        case 'add':
            $new = array_values(array_diff($list, $flat($announce, $tiers)));
            if (!$new) {
                $notes[] = te_t('the_trackers_to_add_were_already');
                break;
            }
            if ($announce === null || $announce === '') {
                $announce = $new[0];
            }
            if ($ops['trk_separate']) {
                foreach ($new as $u) {
                    $tiers[] = [$u];
                }
            } else {
                $tiers[] = $new;
            }
            break;
        case 'remove':
            if ($announce !== null && te_url_matches($announce, $list)) {
                $announce = null;
            }
            $tiers = array_map(
                static fn(array $tier): array => array_values(array_filter($tier, static fn(string $u): bool => !te_url_matches($u, $list))),
                $tiers
            );
            break;
        case 'find':
            $map = static function (string $u) use ($ops, &$notes): string {
                $n = str_replace($ops['trk_find'], $ops['trk_repl'], $u);
                if ($n !== $u && !te_valid_url($n, ['http', 'https', 'udp'])) {
                    $notes[] = te_t('the_url_is_invalid_after_replacement') . $u;
                    return $u;
                }
                return $n;
            };
            if ($announce !== null) {
                $announce = $map($announce);
            }
            $tiers = array_map(static fn(array $tier): array => array_map($map, $tier), $tiers);
            break;
    }

    if ($ops['prune_dead'] && $dead) {
        $before = $flat($announce, $tiers);
        if (!array_diff($before, $dead)) {
            $notes[] = te_t('all_trackers_are_unreachable_the_list');
        } else {
            if ($announce !== null && in_array($announce, $dead, true)) {
                $announce = null;
            }
            $tiers = array_map(
                static fn(array $tier): array => array_values(array_diff($tier, $dead)),
                $tiers
            );
            $removed = count($before) - count($flat($announce, $tiers));
            if ($removed > 0) {
                $notes[] = te_t('unreachable_trackers_removed') . $removed;
            }
        }
    }

    $tiers = array_values(array_filter(array_map(
        static fn(array $tier): array => array_values(array_unique($tier)),
        $tiers
    )));
    if (($announce === null || $announce === '') && $tiers && $announce !== $origAnnounce) {
        $announce = $tiers[0][0];
    }
    if ($announce !== $origAnnounce) {
        $t->setAnnounce($announce);
        $changed = true;
    }
    if ($tiers !== $origTiers) {
        $t->setAnnounceList($tiers);
        $changed = true;
    }

    // --- метаданные
    if ($ops['comment_mode'] !== 'keep') {
        $v = $ops['comment_mode'] === 'set' && $ops['comment'] !== '' ? $ops['comment'] : null;
        if ($v !== $t->getComment()) {
            $t->setComment($v);
            $changed = true;
        }
    }
    if ($ops['by_mode'] !== 'keep') {
        $v = $ops['by_mode'] === 'set' && $ops['by'] !== '' ? $ops['by'] : null;
        if ($v !== $t->getCreatedBy()) {
            $t->setCreatedBy($v);
            $changed = true;
        }
    }
    if ($ops['date_mode'] === 'now') {
        $t->setCreationDate(time());
        $changed = true;
    } elseif ($ops['date_mode'] === 'clear' && $t->getCreationDate() !== null) {
        $t->setCreationDate(null);
        $changed = true;
    }
    if ($ops['clear_seeds']) {
        if ($t->getUrlList()->toArray()) {
            $t->setUrlList([]);
            $changed = true;
        }
        if ($t->getHttpSeeds()->toArray()) {
            $t->setHttpSeeds([]);
            $changed = true;
        }
    }
    if ($ops['private'] !== 'keep') {
        $want = $ops['private'] === 'on';
        if ($want !== $t->isPrivate()) {
            if ($info['signed']) {
                throw new RuntimeException(te_t('the_torrent_is_signed_private_cannot'));
            }
            $t->setPrivate($want);
            $changed = true;
            $notes[] = te_t('private_changed_the_info_hash_is');
        }
    }

    return [$t, $notes, $changed];
}

/** @return array{ok:int,unchanged:int,error:int} */
function te_batch_apply(string $token, array &$b, array $ids, array $ops, array $dead): array
{
    $st = ['ok' => 0, 'unchanged' => 0, 'error' => 0];
    foreach ($b['items'] as $k => $it) {
        $id = (int) $it['id'];
        if (!in_array($id, $ids, true)) {
            continue;
        }
        try {
            $raw = te_batch_raw($token, $id);
            if ($raw === null) {
                throw new RuntimeException(te_t('file_not_found_in_the_temporary'));
            }
            [$t, $notes, $changed] = te_batch_apply_one(TorrentFile::loadFromString($raw), $ops, $dead);
            if ($changed) {
                te_batch_put($token, $b, $id, $t->storeToString());
            }
            $b['items'][$k]['status'] = $changed ? 'ok' : 'unchanged';
            $b['items'][$k]['msg']    = implode('; ', $notes);
            $st[$changed ? 'ok' : 'unchanged']++;
        } catch (Throwable $e) {
            $b['items'][$k]['status'] = 'error';
            $b['items'][$k]['msg']    = $e->getMessage();
            $st['error']++;
        }
    }
    return $st;
}

/** Собирает ZIP (торренты + report.csv) во временный файл, возвращает путь. */
function te_batch_zip(string $token, array $b, array $ids): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException(te_t('the_php_zip_extension_ziparchive_is'));
    }
    $tmp = tempnam(sys_get_temp_dir(), 'tez');
    $zip = new ZipArchive();
    if ($tmp === false || $zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException(te_t('could_not_create_the_zip_archive'));
    }

    $used = [];
    $rows = [['file', 'status', 'message', 'info_hash_before', 'info_hash_after']];
    foreach ($b['items'] as $it) {
        if (!in_array((int) $it['id'], $ids, true)) {
            continue;
        }
        $raw = te_batch_raw($token, (int) $it['id']);
        if ($raw === null) {
            continue;
        }
        $name = $it['name'];
        for ($n = 2; isset($used[strtolower($name)]); $n++) {
            $name = preg_replace('/\.torrent$/i', '', $it['name']) . ' (' . $n . ').torrent';
        }
        $used[strtolower($name)] = true;
        $zip->addFromString($name, $raw);
        $rows[] = [
            $name, $it['status'], $it['msg'],
            $it['orig_hash'][1] ?? ($it['orig_hash'][2] ?? ''), $it['hash'][1] ?? ($it['hash'][2] ?? ''),
        ];
    }
    $fh = fopen('php://temp', 'w+');
    foreach ($rows as $r) {
        fputcsv($fh, array_map(static fn($v): string => te_csv_safe((string) $v), $r), ',', '"', '');
    }
    rewind($fh);
    $zip->addFromString('report.csv', "\xEF\xBB\xBF" . stream_get_contents($fh));
    fclose($fh);
    $zip->close();
    return $tmp;
}

// --------------------------------------------------------------------
// Предпросмотр изменений (diff)
// --------------------------------------------------------------------

/** Снимок полей торрента, которые редактор умеет менять. */
function te_snapshot(TorrentFile $t): array
{
    return [
        'name'       => (string) $t->getName(),
        'announce'   => (string) $t->getAnnounce(),
        'tiers'      => array_map(static fn(array $tier): array => array_values($tier), array_values($t->getAnnounceList()->toArray())),
        'comment'    => (string) $t->getComment(),
        'created_by' => (string) $t->getCreatedBy(),
        'created'    => $t->getCreationDate()?->getTimestamp(),
        'private'    => (bool) $t->isPrivate(),
        'url_list'   => array_values($t->getUrlList()->toArray()),
        'httpseeds'  => array_values($t->getHttpSeeds()->toArray()),
        'files'      => array_column(te_files($t), 'path'),
        'hash'       => array_map('strval', $t->getInfoHashes()),
    ];
}

/**
 * Различия двух снимков в виде строк таблицы:
 *   {f, old, new[, warn]} | {f, add[], del[]} | {f, pairs[[old,new]], more}
 */
function te_diff(array $a, array $b, int $maxPairs = 50): array
{
    $rows = [];
    $flat = static function (array $s): array {
        $all = $s['announce'] !== '' ? [$s['announce']] : [];
        foreach ($s['tiers'] as $tier) {
            foreach ($tier as $u) {
                $all[] = $u;
            }
        }
        return array_values(array_unique($all));
    };
    $listRow = static function (string $label, array $old, array $new) use (&$rows): bool {
        $add = array_values(array_diff($new, $old));
        $del = array_values(array_diff($old, $new));
        if ($add || $del) {
            $rows[] = ['f' => $label, 'add' => $add, 'del' => $del];
            return true;
        }
        return false;
    };
    $fmtDate = static fn(?int $ts): string => $ts === null ? '' : date('Y-m-d H:i', $ts);

    if ($a['name'] !== $b['name']) {
        $rows[] = ['f' => te_t('name_name'), 'old' => $a['name'], 'new' => $b['name']];
    }
    if ($a['announce'] !== $b['announce']) {
        $rows[] = ['f' => te_t('primary_announce'), 'old' => $a['announce'], 'new' => $b['announce']];
    }
    if (!$listRow(te_t('trackers'), $flat($a), $flat($b)) && $a['tiers'] !== $b['tiers']) {
        $rows[] = ['f' => te_t('trackers_tiers'), 'old' => te_t('diff_tiers_count', count($a['tiers'])), 'new' => te_t('diff_tiers_count_changed', count($b['tiers']))];
    }
    if ($a['comment'] !== $b['comment']) {
        $rows[] = ['f' => te_t('comment'), 'old' => $a['comment'], 'new' => $b['comment']];
    }
    if ($a['created_by'] !== $b['created_by']) {
        $rows[] = ['f' => te_t('created_by_created_by'), 'old' => $a['created_by'], 'new' => $b['created_by']];
    }
    if ($a['created'] !== $b['created']) {
        $rows[] = ['f' => te_t('creation_date'), 'old' => $fmtDate($a['created']), 'new' => $fmtDate($b['created'])];
    }
    if ($a['private'] !== $b['private']) {
        $rows[] = ['f' => 'Private', 'old' => te_t($a['private'] ? 'yes' : 'no'), 'new' => te_t($b['private'] ? 'yes' : 'no')];
    }
    $listRow(te_t('web_seeds_url_list'), $a['url_list'], $b['url_list']);
    $listRow(te_t('http_seeds_httpseeds'), $a['httpseeds'], $b['httpseeds']);

    if (count($a['files']) === count($b['files'])) {
        $pairs = [];
        foreach ($a['files'] as $i => $old) {
            if ($old !== $b['files'][$i]) {
                $pairs[] = [$old, $b['files'][$i]];
            }
        }
        if ($pairs) {
            $rows[] = ['f' => te_t('diff_files_renamed', count($pairs)), 'pairs' => array_slice($pairs, 0, $maxPairs), 'more' => max(0, count($pairs) - $maxPairs)];
        }
    }
    if ($a['hash'] !== $b['hash']) {
        $rows[] = ['f' => te_t('info_hash_will_change'), 'old' => implode(' / ', $a['hash']), 'new' => implode(' / ', $b['hash']), 'warn' => true];
    }

    return $rows;
}

/**
 * Пробный прогон пакетных операций без записи: что изменится в каждом из выбранных торрентов.
 *
 * @return array{items:list<array>,summary:array{change:int,same:int,error:int}}
 */
function te_batch_preview(string $token, array $b, array $ids, array $ops, array $dead): array
{
    $items   = [];
    $summary = ['change' => 0, 'same' => 0, 'error' => 0];
    foreach ($b['items'] as $it) {
        $id = (int) $it['id'];
        if (!in_array($id, $ids, true)) {
            continue;
        }
        $row = ['id' => $id, 'name' => (string) $it['name'], 'status' => 'same', 'notes' => [], 'diff' => [], 'error' => ''];
        try {
            $raw = te_batch_raw($token, $id);
            if ($raw === null) {
                throw new RuntimeException(te_t('file_not_found_in_the_temporary'));
            }
            $t      = TorrentFile::loadFromString($raw);
            $before = te_snapshot($t);
            [$t2, $notes, $changed] = te_batch_apply_one($t, $ops, $dead);
            $row['notes'] = $notes;
            $row['diff']  = te_diff($before, te_snapshot($t2), 20);
            if ($row['diff'] || $changed) {
                $row['status'] = 'change';
            }
        } catch (Throwable $e) {
            $row['status'] = 'error';
            $row['error']  = $e->getMessage();
        }
        $summary[$row['status'] === 'change' ? 'change' : ($row['status'] === 'error' ? 'error' : 'same')]++;
        $items[] = $row;
    }

    return ['items' => $items, 'summary' => $summary];
}

/**
 * Недоступные трекеры выбранных торрентов (с перепроверкой). Результат кэшируется в пакете на 10 минут:
 * «Предпросмотр» и последующее «Применить» работают с одним и тем же списком.
 *
 * @return array{dead:list<string>,ok:int,unknown:int,skipped:int,blocked:int,cached:bool}
 */
function te_batch_dead(string $token, array &$b, array $ids): array
{
    $urls = array_map('strval', array_keys(te_batch_trackers($token, $b, $ids)));
    sort($urls);
    $key = sha1(implode("\n", $urls));
    $c   = $b['dead_cache'] ?? null;
    if (is_array($c) && ($c['key'] ?? '') === $key && time() - (int) ($c['t'] ?? 0) < 600 && is_array($c['report'] ?? null)) {
        return ['cached' => true] + $c['report'];
    }

    $rep = ['dead' => [], 'ok' => 0, 'unknown' => 0, 'skipped' => 0, 'blocked' => 0, 'cached' => false];
    foreach (te_probe_trackers($urls, [], TE_PROBE_RETRIES) as $u => $r) {
        match ($r['status']) {
            'timeout', 'error' => $rep['dead'][] = (string) $u,
            'ok'               => $rep['ok']++,
            'unknown'          => $rep['unknown']++,
            'blocked'          => $rep['blocked']++,
            default            => $rep['skipped']++,
        };
    }
    $b['dead_cache'] = ['key' => $key, 't' => time(), 'report' => $rep];

    return $rep;
}

/** Обработчики fetch-запросов страницы (отвечают JSON). */
function te_ajax(string $action): array
{
    $csrfOk = static fn(string $expected): bool => hash_equals($expected, (string) ($_POST['csrf'] ?? ''));

    if ($action === 'magnet_fetch') {
        if (!verify_post_check((string) ($_POST['post_key'] ?? ''), true)) {
            throw new RuntimeException(te_t('invalid_authorization_token_reload_the_page'));
        }
        $bt = (string) ($_POST['batch'] ?? '');
        if ($bt !== '') {
            $b = te_batch_load($bt);
            if ($b === null) {
                throw new RuntimeException(te_t('the_batch_was_not_found_or'));
            }
            if (!$csrfOk($b['csrf'])) {
                throw new RuntimeException(te_t('invalid_csrf_token'));
            }
        }
        $r = te_magnet_fetch((string) ($_POST['magnet'] ?? ''));

        $b = $bt !== '' ? te_batch_load($bt) : null;       // перечитываем: за время загрузки пакет мог измениться
        if ($b === null) {
            [$bt, $b] = te_batch_new();
        }
        $item = te_batch_add($bt, $b, $r['raw'], $r['name']);
        te_batch_save($bt, $b);
        return ['ok' => true, 'batch' => $bt, 'csrf' => $b['csrf'], 'id' => $item['id'], 'name' => $item['name'], 'stats' => $r['stats']];
    }

    if ($action === 'check_trackers') {
        $state = te_state_load((string) ($_POST['state'] ?? ''));
        if ($state === null) {
            throw new RuntimeException(te_t('the_editor_state_has_expired_upload'));
        }
        if (!$csrfOk($state['csrf'])) {
            throw new RuntimeException(te_t('invalid_csrf_token'));
        }
        $urls = [];
        foreach (is_array($_POST['urls'] ?? null) ? $_POST['urls'] : [] as $u) {
            if (is_string($u) && trim($u) !== '') {
                $urls[] = trim($u);
            }
        }
        $h = te_tracker_hash(TorrentFile::loadFromString($state['raw'])->getInfoHashes(true));
        return ['ok' => true, 'results' => array_values(te_probe_trackers(array_slice(array_values(array_unique($urls)), 0, 200), $h !== null ? [$h] : [], TE_PROBE_RETRIES))];
    }

    if ($action === 'preview') {
        $state = te_state_load((string) ($_POST['state'] ?? ''));
        if ($state === null) {
            throw new RuntimeException(te_t('the_editor_state_has_expired_upload'));
        }
        if (!$csrfOk($state['csrf'])) {
            throw new RuntimeException(te_t('invalid_csrf_token'));
        }
        $t      = TorrentFile::loadFromString($state['raw']);
        $info   = te_info($t);
        $before = te_snapshot($t);
        [$errs, $t2] = apply_changes($t, form_from_post(), $info);

        return ['ok' => true, 'errors' => array_values($errs), 'diff' => $errs ? [] : te_diff($before, te_snapshot($t2))];
    }

    if ($action === 'batch_preview') {
        $bt = (string) ($_POST['batch'] ?? '');
        $b  = te_batch_load($bt);
        if ($b === null) {
            throw new RuntimeException(te_t('the_batch_was_not_found_or'));
        }
        if (!$csrfOk($b['csrf'])) {
            throw new RuntimeException(te_t('invalid_csrf_token'));
        }
        $ids = array_values(array_unique(array_map('intval', is_array($_POST['sel'] ?? null) ? $_POST['sel'] : [])));
        if (!$ids) {
            throw new RuntimeException(te_t('no_torrents_are_selected'));
        }
        $ops = te_batch_ops_from_post();
        if ($errs = te_batch_ops_validate($ops)) {
            throw new RuntimeException(implode(' ', $errs));
        }
        $rep = null;
        if ($ops['prune_dead']) {
            $rep = te_batch_dead($bt, $b, $ids);
            te_batch_save($bt, $b);
        }

        return ['ok' => true, 'dead_report' => $rep] + te_batch_preview($bt, $b, $ids, $ops, $rep['dead'] ?? []);
    }

    // batch_check
    $b = te_batch_load((string) ($_POST['batch'] ?? ''));
    if ($b === null) {
        throw new RuntimeException(te_t('the_batch_was_not_found_or'));
    }
    if (!$csrfOk($b['csrf'])) {
        throw new RuntimeException(te_t('invalid_csrf_token'));
    }
    $ids = array_map('intval', is_array($_POST['sel'] ?? null) ? $_POST['sel'] : []);
    $map = te_batch_trackers((string) $_POST['batch'], $b, $ids);
    $out = [];
    foreach (te_probe_trackers(array_map('strval', array_keys($map)), [], TE_PROBE_RETRIES) as $url => $r) {
        $r['torrents'] = $map[$url] ?? 0;
        $out[] = $r;
    }
    return ['ok' => true, 'results' => $out];
}

// ====================================================================
// ОБРАБОТКА ЗАПРОСА — БЕЗ PHP-СЕССИЙ
// ====================================================================
$errors     = [];
$notice     = null;
$torrent    = null;
$tinfo      = null;
$form       = null;
$state      = null;
$stateToken = '';
$batch      = null;
$batchToken = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    // кнопки «в редактор» / «убрать» внутри таблицы пакета
    if (isset($_POST['edit'])) {
        $action = 'batch_edit';
        $_POST['id'] = $_POST['edit'];
    } elseif (isset($_POST['remove'])) {
        $action = 'batch_remove';
        $_POST['id'] = $_POST['remove'];
    }

    if (!$_POST && !$_FILES && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $errors[] = te_t('the_request_exceeded_post_max_size');
    } elseif (in_array($action, ['magnet_fetch', 'check_trackers', 'batch_check', 'preview', 'batch_preview'], true)) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();   // не блокируем остальные запросы пользователя на время сетевых операций
        }
        @set_time_limit(TE_MAGNET_TIMEOUT + 45);
        try {
            te_json(te_ajax($action));
        } catch (Throwable $e) {
            te_json(['ok' => false, 'error' => $e->getMessage()]);
        }
    } elseif ($action === 'upload') {
        $files = te_uploaded_files('torrent');
        if (!verify_post_check((string) ($_POST['post_key'] ?? ''), true)) {
            $errors[] = te_t('invalid_authorization_token_reload_the_page_2');
        } elseif (!$files) {
            $errors[] = te_t('the_file_was_not_uploaded');
        } elseif (count($files) === 1) {
            $f = $files[0];
            if ($f['error'] !== UPLOAD_ERR_OK) {
                $errors[] = te_t('the_file_was_not_uploaded');
            } elseif ($f['size'] > TE_MAX_UPLOAD) {
                $errors[] = te_t('the_file_is_too_large');
            } else {
                try {
                    [$stateToken, $state] = te_open_editor((string) file_get_contents($f['tmp']), $f['name']);
                } catch (Throwable $e) {
                    $errors[] = te_t('parsing_saving_error') . $e->getMessage();
                    $state = null;
                    $stateToken = '';
                }
            }
        } else {
            // несколько файлов -> пакетный режим
            try {
                [$batchToken, $batch] = te_batch_new();
                $errors = te_batch_add_uploads($batchToken, $batch, $files);
                if (!$batch['items']) {
                    te_batch_delete($batchToken);
                    $batch = null;
                    $batchToken = '';
                } else {
                    te_batch_save($batchToken, $batch);
                    $notice = te_t('batch_torrents_added', count($batch['items']));
                }
            } catch (Throwable $e) {
                $errors[] = te_t('could_not_create_the_batch') . $e->getMessage();
                $batch = null;
                $batchToken = '';
            }
        }
    } elseif (str_starts_with($action, 'batch_')) {
        $batchToken = (string) ($_POST['batch'] ?? '');
        $batch = te_batch_load($batchToken);

        if ($batch === null) {
            $errors[] = te_t('the_batch_was_not_found_or_2');
            $batchToken = '';
        } elseif (!hash_equals($batch['csrf'], (string) ($_POST['csrf'] ?? ''))) {
            http_response_code(400);
            exit(te_t('invalid_csrf_token'));
        } else {
            $ids = array_values(array_unique(array_map('intval', is_array($_POST['sel'] ?? null) ? $_POST['sel'] : [])));
            try {
                switch ($action) {
                    case 'batch_add_files':
                        $before = count($batch['items']);
                        $errors = te_batch_add_uploads($batchToken, $batch, te_uploaded_files('torrent'));
                        te_batch_save($batchToken, $batch);
                        if (count($batch['items']) > $before) {
                            $notice = te_t('torrents_added', count($batch['items']) - $before);
                        }
                        break;

                    case 'batch_remove':
                        $rid = (int) ($_POST['id'] ?? 0);
                        $batch['items'] = array_values(array_filter($batch['items'], static fn(array $it): bool => (int) $it['id'] !== $rid));
                        @unlink(te_batch_path($batchToken, $rid));
                        if (!$batch['items']) {
                            te_batch_delete($batchToken);
                            $batch = null;
                            $batchToken = '';
                            $notice = te_t('the_batch_is_empty_and_has');
                        } else {
                            te_batch_save($batchToken, $batch);
                        }
                        break;

                    case 'batch_edit':
                        $rid = (int) ($_POST['id'] ?? 0);
                        $raw = te_batch_raw($batchToken, $rid);
                        $name = null;
                        foreach ($batch['items'] as $it) {
                            if ((int) $it['id'] === $rid) {
                                $name = $it['name'];
                            }
                        }
                        if ($raw === null || $name === null) {
                            throw new RuntimeException(te_t('batch_item_not_found'));
                        }
                        [$stateToken, $state] = te_open_editor($raw, $name, $batchToken, $rid);
                        $batch = null;
                        break;

                    case 'batch_apply':
                        if (!$ids) {
                            $errors[] = te_t('no_torrents_are_selected');
                            break;
                        }
                        $ops = te_batch_ops_from_post();
                        if ($errs = te_batch_ops_validate($ops)) {
                            $errors = $errs;
                            break;
                        }
                        @set_time_limit(180);
                        $dead = [];
                        $rep  = null;
                        if ($ops['prune_dead']) {
                            $rep  = te_batch_dead($batchToken, $batch, $ids);
                            $dead = $rep['dead'];
                        }
                        $st = te_batch_apply($batchToken, $batch, $ids, $ops, $dead);
                        te_batch_save($batchToken, $batch);
                        $notice = te_t('done_changed_d_unchanged_d_with', $st['ok'], $st['unchanged'], $st['error']);
                        if ($rep !== null) {
                            $notice .= ' ' . te_t('dead_trackers_found', count($dead), $rep['cached'] ? te_t('dead_from_preview') : '');
                            if ($rep['unknown'] || $rep['skipped']) {
                                $notice .= te_t('undetermined_d_not_checked_d_such', $rep['unknown'], $rep['skipped']);
                            }
                        }
                        break;

                    case 'batch_zip':
                        $zipIds = $ids ?: array_map(static fn(array $it): int => (int) $it['id'], $batch['items']);
                        $tmp = te_batch_zip($batchToken, $batch, $zipIds);
                        te_clean_output();
                        header('Content-Type: application/zip');
                        header('Content-Length: ' . filesize($tmp));
                        header('Content-Disposition: attachment; filename="torrents-' . date('Ymd-His') . '.zip"');
                        header('Cache-Control: no-store');
                        readfile($tmp);
                        @unlink($tmp);
                        exit;

                    case 'batch_close':
                        te_batch_delete($batchToken);
                        $batch = null;
                        $batchToken = '';
                        break;

                    case 'batch_open':
                        break;
                }
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }
    } else {
        $stateToken = (string) ($_POST['state'] ?? '');
        $state = te_state_load($stateToken);

        if ($state === null) {
            $errors[] = te_t('the_temporary_state_was_not_found');
            $stateToken = '';
        } elseif (!hash_equals($state['csrf'], (string) ($_POST['csrf'] ?? ''))) {
            http_response_code(400);
            exit(te_t('invalid_csrf_token'));
        } elseif ($action === 'reset' || $action === 'back_batch') {
            $bt = (string) ($state['batch'] ?? '');
            te_state_delete($stateToken);
            $state = null;
            $stateToken = '';
            if ($action === 'back_batch' && ($batch = te_batch_load($bt)) !== null) {
                $batchToken = $bt;
            } elseif ($action === 'back_batch') {
                $batch = null;
                $errors[] = te_t('the_batch_has_expired');
            }
        } elseif ($action === 'update' || $action === 'download' || $action === 'save_batch') {
            try {
                $t    = TorrentFile::loadFromString($state['raw']);
                $info = te_info($t);
            } catch (Throwable) {
                $t = null;
                $errors[] = te_t('the_temporary_file_is_corrupted_upload');
                te_state_delete($stateToken);
                $state = null;
                $stateToken = '';
            }

            if ($t !== null) {
                $form = form_from_post();
                [$errors, $t] = apply_changes($t, $form, $info);

                if (!$errors) {
                    $raw = $t->storeToString();
                    $state['raw']  = $raw;
                    $state['file'] = safe_download_name($form['filename']);
                    te_state_save($stateToken, $state);

                    if ($action === 'download') {
                        $name = $state['file'];
                        te_clean_output();
                        header('Content-Type: application/x-bittorrent');
                        header('Content-Length: ' . strlen($raw));
                        header('Content-Disposition: attachment; filename="'
                            . preg_replace('/[^\x20-\x7e]/', '_', $name) . '"; filename*=UTF-8\'\''
                            . rawurlencode($name));
                        header('Cache-Control: no-store');
                        echo $raw;
                        exit;
                    }

                    if ($action === 'save_batch' && ($state['batch'] ?? '') !== '') {
                        $bt = (string) $state['batch'];
                        $bb = te_batch_load($bt);
                        if ($bb === null) {
                            $errors[] = te_t('the_batch_has_expired_you_cannot');
                        } else {
                            try {
                                te_batch_put($bt, $bb, (int) $state['item'], $raw, $state['file']);
                                foreach ($bb['items'] as $k => $it) {
                                    if ((int) $it['id'] === (int) $state['item']) {
                                        $bb['items'][$k]['status'] = 'ok';
                                        $bb['items'][$k]['msg']    = te_t('edited_in_the_editor');
                                    }
                                }
                                te_batch_save($bt, $bb);
                                te_state_delete($stateToken);
                                $state = null;
                                $stateToken = '';
                                $batch = $bb;
                                $batchToken = $bt;
                                $notice = te_t('changes_saved_to_the_batch');
                            } catch (Throwable $e) {
                                $errors[] = $e->getMessage();
                            }
                        }
                    } else {
                        $notice = te_t('changes_applied_check_the_data_and');
                        $form   = null;
                    }
                }
            }
        }
    }
}

if ($state !== null) {
    try {
        $torrent = TorrentFile::loadFromString($state['raw']);
        $tinfo   = te_info($torrent);
        $fromPost = $form !== null;
        $form   ??= form_from_torrent($torrent, $tinfo);
        if (!$fromPost) {
            $form['filename'] = $state['file'];
        }
    } catch (Throwable) {
        te_state_delete($stateToken);
        $state = null;
        $stateToken = '';
        $torrent = null;
        $tinfo   = null;
    }
}

$csrf = $state['csrf'] ?? '';

if (!TE_STANDALONE && function_exists('stdhead')) {
    stdhead(te_t('torrent_editor'));
}



// ====================================================================
// ВЫВОД
// ====================================================================

if (TE_STANDALONE):
?>
<!DOCTYPE html>
<html lang="ru" data-bs-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h(te_t('torrent_editor_admin_panel')) ?></title>
<?php endif; ?>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Oswald:wght@500;600&display=swap">
<link rel="stylesheet" href="<?= $BASEURL ?>/include/templates/default/style/st-ui.css?ver=7">
<script>
    // тема по системным настройкам; на вашем сайте уберите, если тема уже выставляется
    if (matchMedia('(prefers-color-scheme: dark)').matches) {
        document.documentElement.setAttribute('data-bs-theme', 'dark');
    }
</script>
<style>
/* Мелкие доработки поверх st-ui.css (только для этой страницы) */
.st-page .st-kpi__lbl { text-transform: uppercase; letter-spacing: .06em; font-weight: 600; }
.st-page .te-hash { font-family: ui-monospace, Consolas, "Courier New", monospace; letter-spacing: .03em; word-break: break-all; }
.st-page .te-mono { font-family: ui-monospace, Consolas, "Courier New", monospace; font-size: .88em; }
.st-page .table > thead th {
    text-transform: uppercase; letter-spacing: .05em; font-size: .78em;
    color: var(--bs-secondary-color); background: var(--bs-tertiary-bg); border-bottom-width: 1px;
}
.st-page .form-label { font-size: .85em; font-weight: 600; color: var(--bs-secondary-color); margin-bottom: .3rem; }
.st-page .form-control, .st-page .form-select { border-radius: .65rem; }
.st-page .input-group > .form-control:not(:last-child) { border-top-right-radius: 0; border-bottom-right-radius: 0; }
.st-page .input-group-text { background: var(--bs-tertiary-bg); color: var(--bs-secondary-color); border-radius: .65rem 0 0 .65rem; }
.st-page .input-group > .btn { border-radius: 0 .65rem .65rem 0; }
.st-page .te-tier { position: relative; }
.st-page .te-tier .btn-del { position: absolute; top: .4rem; right: .4rem; }
</style>

<?php if (TE_STANDALONE): ?>
</head>
<body>
<?php endif; ?>

<div class="container st-page my-3">

    <!-- Шапка -->
    <div class="st-card st-head mb-3">
        <div class="st-head__icon st-soft-primary"><i class="fa-solid fa-file-pen"></i></div>
        <div class="min-w-0">
            <h1 class="st-title"><?= h(te_t('torrent_editor')) ?></h1>
            <div class="st-meta" style="font-size:.95rem"><?= h(te_t('trackers_metadata_and_file_paths_inside')) ?></div>
        </div>
        <span class="st-badge st-soft-muted ms-auto"><i class="fa-solid fa-toolbox"></i> <?= h(TE_VERSION) ?></span>
    </div>

<?php if ($errors): ?>
    <div class="alert alert-danger rounded-4 mb-3">
        <ul class="mb-0 ps-3">
            <?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
<?php if ($notice): ?>
    <div class="alert alert-success rounded-4 mb-3"><i class="fa-solid fa-circle-check me-2"></i><?= h($notice) ?></div>
<?php endif; ?>

<script>
// Общие утилиты страницы: fetch, вывод результатов проверки трекеров, цикл magnet, пакетный экран.
window.TE_KEY = <?= json_encode(generate_post_check(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
// Строки интерфейса из языкового файла (ключи js_*). Подстановки %s / %d / %1$s.
window.TE_LANG = <?= json_encode(te_js_lang(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.teT = (key, ...args) => {
    let i = 0;
    return String(window.TE_LANG[key] ?? key).replace(/%(?:(\d+)\$)?[sd]/g, (m, n) => String(args[n ? n - 1 : i++] ?? ''));
};
window.TE = (() => {
    const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text !== undefined) e.textContent = text; return e; };
    const post = async (fd) => {
        const r = await fetch(location.href, {method: 'POST', body: fd, credentials: 'same-origin'});
        const t = await r.text();
        try { return JSON.parse(t); }
        catch (_) { throw new Error(teT('js_the_server_did_not_return_json') + t.replace(/<[^>]*>/g, ' ').trim().slice(0, 140)); }
    };
    const submit = (fields) => {
        const f = document.createElement('form'); f.method = 'post';
        for (const [k, v] of Object.entries(fields)) { const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = v; f.appendChild(i); }
        document.body.appendChild(f); f.submit();
    };
    const ST = {ok: ['success', teT('js_reachable')], timeout: ['danger', teT('js_no_reply')], error: ['danger', teT('js_error')], blocked: ['warning', teT('js_blocked')], unknown: ['warning', teT('js_undetermined')], skipped: ['secondary', teT('js_not_checked')]};

    const renderTrackers = (box, results) => {
        box.replaceChildren();
        const checked = results.filter(r => r.status !== 'skipped');
        const alive = results.filter(r => r.status === 'ok').length;
        box.append(el('div', 'fw-semibold mb-2', teT('js_trackers_available', alive, checked.length)
            + (results.length > checked.length ? teT('js_trackers_not_checked', results.length - checked.length) : '')));
        const wrap = el('div', 'table-responsive'), tb = el('table', 'table table-sm align-middle mb-0');
        const head = el('tr'); [teT('js_tracker'), teT('js_status'), teT('js_response'), teT('js_seeds_leeches'), teT('js_note')].forEach(t => head.append(el('th', '', t)));
        const thead = el('thead'); thead.append(head); tb.append(thead);
        const body = el('tbody');
        results.forEach(r => {
            const tr = el('tr'), [cls, label] = ST[r.status] || ['secondary', r.status];
            tr.append(el('td', 'te-mono text-break', r.url));
            const s = el('td'); s.append(el('span', `badge text-bg-${cls}`, label)); tr.append(s);
            tr.append(el('td', 'text-nowrap', r.ms != null ? r.ms + teT('js_ms') : '—'));
            tr.append(el('td', 'text-nowrap', r.seeders != null ? `${r.seeders} / ${r.leechers}` : '—'));
            tr.append(el('td', 'st-meta', (r.torrents ? teT('js_torrents_count', r.torrents) : '') + (r.message || '')));
            body.append(tr);
        });
        tb.append(body); wrap.append(tb); box.append(wrap);
    };

    // Последовательно получает метаданные по списку magnet-ссылок (по одному запросу на ссылку).
    const runMagnets = async (lines, state, log) => {
        let ok = 0, lastId = null;
        for (const [i, line] of lines.entries()) {
            const row = el('div', 'st-meta mb-1', teT('js_magnet_searching', i + 1, <?= (int) TE_MAGNET_TIMEOUT ?>));
            log.append(row);
            const fd = new FormData();
            fd.set('action', 'magnet_fetch'); fd.set('magnet', line); fd.set('post_key', window.TE_KEY);
            if (state.batch) { fd.set('batch', state.batch); fd.set('csrf', state.csrf); }
            try {
                const j = await post(fd);
                if (j.ok) { state.batch = j.batch; state.csrf = j.csrf; ok++; lastId = j.id; row.className = 'text-success mb-1'; row.textContent = `#${i + 1}: ✓ ${j.name} — ${j.stats}`; }
                else { row.className = 'text-danger mb-1'; row.textContent = `#${i + 1}: ✗ ${j.error}`; }
            } catch (e) { row.className = 'text-danger mb-1'; row.textContent = `#${i + 1}: ✗ ${e.message}`; }
        }
        return {ok, total: lines.length, state, lastId};
    };
    // --- Предпросмотр изменений ---
    const renderDiff = (box, rows) => {
        if (!rows.length) { box.append(el('div', 'st-meta', teT('js_no_changes'))); return; }
        const tb = el('table', 'table table-sm align-middle mb-0'), thead = el('thead'), hr = el('tr');
        [teT('js_field'), teT('js_was'), teT('js_will_be')].forEach(t => hr.append(el('th', '', t))); thead.append(hr); tb.append(thead);
        const body = el('tbody');
        const val = v => (v === '' || v == null) ? '—' : String(v);
        rows.forEach(r => {
            const tr = el('tr'); tr.append(el('td', 'fw-semibold text-nowrap', r.f));
            if (r.add || r.del) {
                const td = el('td', 'te-mono text-break'); td.colSpan = 2;
                (r.del || []).forEach(u => td.append(el('div', 'text-danger', '− ' + u)));
                (r.add || []).forEach(u => td.append(el('div', 'text-success', '+ ' + u)));
                tr.append(td);
            } else if (r.pairs) {
                const td = el('td', 'te-mono text-break'); td.colSpan = 2;
                r.pairs.forEach(p => td.append(el('div', '', p[0] + '  →  ' + p[1])));
                if (r.more) td.append(el('div', 'st-meta', teT('js_and_more', r.more)));
                tr.append(td);
            } else {
                tr.append(el('td', 'text-break text-danger', val(r.old)));
                tr.append(el('td', 'text-break ' + (r.warn ? 'text-warning-emphasis fw-semibold' : 'text-success'), val(r.new)));
            }
            body.append(tr);
        });
        tb.append(body); const wrap = el('div', 'table-responsive'); wrap.append(tb); box.append(wrap);
    };
    const renderPreview = (box, j) => {
        box.replaceChildren();
        const wrap = el('div', 'border rounded-4 p-3');
        if (j.errors && j.errors.length) {
            wrap.append(el('div', 'fw-semibold text-danger mb-1', teT('js_the_changes_will_not_be_applied')));
            j.errors.forEach(e => wrap.append(el('div', 'text-danger', e)));
        } else {
            wrap.append(el('div', 'fw-semibold mb-2', j.diff.length ? teT('js_fields_to_change', j.diff.length) : teT('js_no_changes_the_torrent_will_stay')));
            if (j.diff.length) renderDiff(wrap, j.diff);
        }
        box.append(wrap);
    };
    const renderBatchPreview = (box, j) => {
        box.replaceChildren();
        const wrap = el('div', 'border rounded-4 p-3'), s = j.summary;
        wrap.append(el('div', 'fw-semibold mb-2', teT('js_preview_summary', s.change, s.same, s.error)));
        if (j.dead_report) {
            const d = j.dead_report;
            wrap.append(el('div', 'mb-2', teT('js_dead_to_remove', d.dead.length)
                + (d.unknown ? teT('js_unknown_stay', d.unknown) : '')
                + (d.skipped ? teT('js_skipped_stay', d.skipped) : '')
                + (d.cached ? teT('js_result_from_the_cache_up_to') : '')));
            if (d.dead.length) {
                const det = el('details', 'mb-2'); det.append(el('summary', 'st-meta', teT('js_show_unreachable')));
                d.dead.forEach(u => det.append(el('div', 'te-mono text-break text-danger', u))); wrap.append(det);
            }
        }
        j.items.forEach((it, i) => {
            const det = el('details', 'mb-1'); if (i < 3 && it.diff.length) det.open = true;
            const sm = el('summary', 'text-break');
            const [cls, label] = it.status === 'error' ? ['danger', teT('js_error')] : it.status === 'change' ? ['success', teT('js_will_change')] : ['secondary', teT('js_unchanged')];
            sm.append(el('span', `badge text-bg-${cls} me-2`, label), document.createTextNode(it.name)); det.append(sm);
            const inner = el('div', 'ms-3 my-1');
            if (it.error) inner.append(el('div', 'text-danger', it.error));
            it.notes.forEach(n => inner.append(el('div', 'st-meta', n)));
            if (it.diff.length) renderDiff(inner, it.diff);
            det.append(inner); wrap.append(det);
        });
        box.append(wrap);
    };
    return {el, post, submit, renderTrackers, renderDiff, renderPreview, renderBatchPreview, runMagnets};
})();

document.addEventListener('DOMContentLoaded', () => {
    const {el, post, submit, renderTrackers, renderBatchPreview, runMagnets} = window.TE;

    // Drag & Drop для загрузки (один или несколько файлов)
    const drop = document.getElementById('drop-zone'), inp = document.getElementById('torrent');
    if (drop && inp) {
        const label = () => { if (inp.files.length) drop.querySelector('.fw-semibold').textContent = inp.files.length > 1 ? teT('js_files_selected', inp.files.length) : inp.files[0].name; };
        drop.addEventListener('click', () => inp.click());
        ['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('bg-body-secondary'); }));
        ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove('bg-body-secondary'); }));
        drop.addEventListener('drop', e => { if (e.dataTransfer.files.length) { inp.files = e.dataTransfer.files; label(); } });
        inp.addEventListener('change', label);
    }

    // Magnet -> пакет
    const go = document.getElementById('magnet-go');
    if (go) go.addEventListener('click', async () => {
        const lines = [...new Set(document.getElementById('magnet-lines').value.split(/\r?\n/).map(s => s.trim()).filter(Boolean))];
        if (!lines.length) return;
        const bf = document.getElementById('batch-form'), log = document.getElementById('magnet-log');
        const state = {batch: bf ? bf.elements['batch'].value : '', csrf: bf ? bf.elements['csrf'].value : ''};
        go.disabled = true; log.replaceChildren();
        const res = await runMagnets(lines, state, log);
        go.disabled = false;
        if (!res.ok) return;
        const next = () => submit({action: (!bf && res.total === 1) ? 'batch_edit' : 'batch_open', batch: res.state.batch, csrf: res.state.csrf, id: String(res.lastId)});
        if (res.ok === res.total) { next(); return; }
        const b = el('button', 'btn btn-primary st-pill mt-2', teT('js_open_batch', res.ok, res.total)); b.type = 'button';
        b.addEventListener('click', () => submit({action: 'batch_open', batch: res.state.batch, csrf: res.state.csrf}));
        log.append(b);
    });

    // Пакетный экран
    const bf = document.getElementById('batch-form');
    if (bf) {
        const all = document.getElementById('sel-all');
        all?.addEventListener('change', () => bf.querySelectorAll('input[name="sel[]"]').forEach(c => { c.checked = all.checked; }));
        const mode = document.getElementById('trk-mode');
        const sync = () => bf.querySelectorAll('[data-trk]').forEach(n => n.classList.toggle('d-none', !n.dataset.trk.split(' ').includes(mode.value)));
        mode?.addEventListener('change', sync); sync();

        document.getElementById('batch-check')?.addEventListener('click', async (ev) => {
            const btn = ev.currentTarget, box = document.getElementById('batch-trk-result');
            if (!bf.querySelector('input[name="sel[]"]:checked')) { box.textContent = teT('js_select_at_least_one_torrent'); return; }
            btn.disabled = true; box.textContent = teT('js_checking_trackers_udp_and_http_https');
            const fd = new FormData(bf); fd.set('action', 'batch_check');
            try { const j = await post(fd); if (j.ok) renderTrackers(box, j.results); else box.textContent = j.error; }
            catch (e) { box.textContent = e.message; }
            btn.disabled = false;
        });

        // Предпросмотр: diff по каждому выбранному торренту; любое изменение формы сбрасывает его.
        const pbox = document.getElementById('batch-preview-box');
        let previewed = false;
        const stale = () => { previewed = false; pbox?.replaceChildren(); };
        bf.addEventListener('input', stale); bf.addEventListener('change', stale);
        document.getElementById('batch-preview')?.addEventListener('click', async (ev) => {
            const btn = ev.currentTarget;
            if (!bf.querySelector('input[name="sel[]"]:checked')) { pbox.textContent = teT('js_select_at_least_one_torrent'); return; }
            btn.disabled = true;
            pbox.textContent = teT('js_calculating_changes') + (bf.querySelector('#prune-dead')?.checked ? teT('js_and_checking_trackers_may_take_up') : '…');
            const fd = new FormData(bf); fd.set('action', 'batch_preview');
            try { const j = await post(fd); if (j.ok) { renderBatchPreview(pbox, j); previewed = true; } else pbox.textContent = j.error; }
            catch (e) { pbox.textContent = e.message; }
            btn.disabled = false;
        });
        document.getElementById('batch-apply')?.addEventListener('click', (ev) => {
            const n = bf.querySelectorAll('input[name="sel[]"]:checked').length;
            if (!previewed && n > 1 && !confirm(teT('js_confirm_no_preview', n))) ev.preventDefault();
        });
    }
});
</script>

<?php if ($batch !== null):
    $items   = $batch['items'];
    $bytes   = array_sum(array_column($items, 'size'));
    $stLabel = [
        'new'       => ['muted',   te_t('loaded')],
        'ok'        => ['success', te_t('changed')],
        'unchanged' => ['info',    te_t('unchanged')],
        'error'     => ['danger',  te_t('error')],
    ];
?>
    <!-- ============ ПАКЕТНАЯ ОБРАБОТКА ============ -->
    <form method="post" id="batch-form" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= h($batch['csrf']) ?>">
        <input type="hidden" name="batch" value="<?= h($batchToken) ?>">
        <button type="submit" name="action" value="batch_open" class="visually-hidden" tabindex="-1" aria-hidden="true">OK</button>

        <div class="st-card mb-3">
            <div class="st-card__head">
                <span class="st-ico st-soft-primary"><i class="fa-solid fa-layer-group"></i></span>
                <?= h(te_t('batch_header', count($items), fmt_bytes($bytes))) ?>
                <span class="ms-auto st-meta"><?= h(te_t('operations_apply_to_the_selected_items')) ?></span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-3" style="width:2.5rem"><input class="form-check-input" type="checkbox" id="sel-all" checked title="<?= h(te_t('select_all')) ?>"></th>
                            <th><?= h(te_t('release')) ?></th><th><?= h(te_t('format')) ?></th><th class="text-nowrap"><?= h(te_t('size')) ?></th><th><?= h(te_t('files')) ?></th><th><?= h(te_t('trackers_2')) ?></th>
                            <th>Info hash</th><th><?= h(te_t('status')) ?></th><th class="text-end pe-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($items as $it):
                        $hv   = $it['hash'][1] ?? ($it['hash'][2] ?? '');
                        [$bc, $bl] = $stLabel[$it['status']] ?? ['muted', (string) $it['status']];
                    ?>
                        <tr>
                            <td class="ps-3"><input class="form-check-input" type="checkbox" name="sel[]" value="<?= (int) $it['id'] ?>" checked></td>
                            <td>
                                <div class="fw-semibold text-break"><?= h($it['name']) ?></div>
                                <?php if ($it['msg'] !== ''): ?><div class="st-meta"><?= h($it['msg']) ?></div><?php endif; ?>
                            </td>
                            <td><span class="st-badge st-soft-info"><?= h($it['fmt']) ?></span></td>
                            <td class="text-nowrap"><?= h(fmt_bytes($it['size'])) ?></td>
                            <td><?= (int) $it['files'] ?></td>
                            <td><?= (int) $it['trackers'] ?></td>
                            <td class="te-mono text-nowrap" title="<?= h($hv) ?>">
                                <?= h(substr($hv, 0, 12)) ?>…
                                <?php if ($it['hash'] !== $it['orig_hash']): ?>
                                    <i class="fa-solid fa-triangle-exclamation text-warning" title="<?= h(te_t('the_info_hash_differs_from_the')) ?>"></i>
                                <?php endif; ?>
                            </td>
                            <td><span class="st-badge st-soft-<?= h($bc) ?>"><?= h($bl) ?></span></td>
                            <td class="text-end pe-3 text-nowrap">
                                <button class="btn btn-sm btn-outline-secondary st-pill" type="submit" name="edit" value="<?= (int) $it['id'] ?>" title="<?= h(te_t('open_in_the_editor')) ?>"><i class="fa-solid fa-pen"></i></button>
                                <button class="btn btn-sm btn-outline-danger st-pill" type="submit" name="remove" value="<?= (int) $it['id'] ?>" title="<?= h(te_t('remove_from_the_batch')) ?>" formnovalidate><i class="fa-solid fa-xmark"></i></button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="st-card mb-3">
            <div class="st-card__head">
                <span class="st-ico st-soft-warning"><i class="fa-solid fa-wand-magic-sparkles"></i></span>
                <?= h(te_t('operations_on_the_selected_items')) ?>
            </div>
            <div class="st-card__body">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="trk-mode"><?= h(te_t('trackers_2')) ?></label>
                        <select class="form-select" name="trk_mode" id="trk-mode">
                            <option value="keep"><?= h(te_t('do_not_change')) ?></option>
                            <option value="replace"><?= h(te_t('replace_the_whole_list')) ?></option>
                            <option value="add"><?= h(te_t('add_trackers')) ?></option>
                            <option value="remove"><?= h(te_t('remove_trackers_url_or_mask')) ?></option>
                            <option value="find"><?= h(te_t('find_and_replace_in_urls')) ?></option>
                        </select>
                    </div>
                    <div class="col-md-8" data-trk="replace add remove">
                        <label class="form-label" for="trk-list"><?= h(te_t('list_one_per_line')) ?></label>
                        <textarea class="form-control te-mono" id="trk-list" name="trk_list" rows="3"
                                  placeholder="<?= h(te_t('batch_tracker_list_placeholder')) ?>"></textarea>
                        <div class="form-check mt-2" data-trk="replace add">
                            <input class="form-check-input" type="checkbox" name="trk_separate" id="trk-sep" value="1">
                            <label class="form-check-label st-meta" for="trk-sep"><?= h(te_t('each_tracker_in_its_own_tier')) ?></label>
                        </div>
                    </div>
                    <div class="col-md-4" data-trk="find">
                        <label class="form-label" for="trk-find"><?= h(te_t('find')) ?></label>
                        <input type="text" class="form-control" id="trk-find" name="trk_find" placeholder="http://old.example">
                    </div>
                    <div class="col-md-4" data-trk="find">
                        <label class="form-label" for="trk-repl"><?= h(te_t('replace_with')) ?></label>
                        <input type="text" class="form-control" id="trk-repl" name="trk_repl" placeholder="https://new.example">
                    </div>
                    <div class="col-12">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="prune_dead" id="prune-dead" value="1">
                            <label class="form-check-label" for="prune-dead">
                                <?= h(te_t('remove_unreachable_trackers_udp_http_https')) ?>
                                <span class="st-meta"><?= h(te_t('failed_ones_are_re_checked_undetermined')) ?></span>
                            </label>
                        </div>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label" for="comment-mode"><?= h(te_t('comment')) ?></label>
                        <select class="form-select mb-2" name="comment_mode" id="comment-mode">
                            <option value="keep"><?= h(te_t('do_not_change')) ?></option><option value="set"><?= h(te_t('set')) ?></option><option value="clear"><?= h(te_t('clear')) ?></option>
                        </select>
                        <input type="text" class="form-control" name="comment" placeholder="<?= h(te_t('comment_text')) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="by-mode"><?= h(te_t('created_by_created_by_2')) ?></label>
                        <select class="form-select mb-2" name="by_mode" id="by-mode">
                            <option value="keep"><?= h(te_t('do_not_change')) ?></option><option value="set"><?= h(te_t('set')) ?></option><option value="clear"><?= h(te_t('clear')) ?></option>
                        </select>
                        <input type="text" class="form-control" name="by" placeholder="<?= h(te_t('for_example_mytracker')) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="date-mode"><?= h(te_t('creation_date')) ?></label>
                        <select class="form-select mb-2" name="date_mode" id="date-mode">
                            <option value="keep"><?= h(te_t('do_not_change')) ?></option><option value="now"><?= h(te_t('set_to_now')) ?></option><option value="clear"><?= h(te_t('clear')) ?></option>
                        </select>
                        <label class="form-label" for="priv-mode">Private *</label>
                        <select class="form-select" name="private" id="priv-mode">
                            <option value="keep"><?= h(te_t('do_not_change')) ?></option><option value="on"><?= h(te_t('enable')) ?></option><option value="off"><?= h(te_t('disable')) ?></option>
                        </select>
                    </div>
                    <div class="col-12">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="clear_seeds" id="clear-seeds" value="1">
                            <label class="form-check-label" for="clear-seeds"><?= h(te_t('remove_web_seeds_and_http_seeds')) ?></label>
                        </div>
                    </div>
                </div>
                <div class="st-meta mt-3"><i class="fa-solid fa-circle-info me-1"></i><?= h(te_t('changing_private_changes_the_info_hash')) ?></div>
                <div id="batch-trk-result" class="mt-3" aria-live="polite"></div>
            </div>
        </div>

        <div id="batch-preview-box" class="mb-3" aria-live="polite"></div>

        <div class="st-submitbar">
            <span class="st-meta"><i class="fa-solid fa-circle-info me-1"></i><?= h(te_t('the_zip_contains_the_selected_torrents')) ?></span>
            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-outline-danger st-pill" type="submit" name="action" value="batch_close" formnovalidate
                        onclick="return confirm(<?= h(json_encode(te_t('close_batch_confirm'), JSON_UNESCAPED_UNICODE)) ?>)"><i class="fa-solid fa-xmark me-1"></i> <?= h(te_t('close_the_batch')) ?></button>
                <button class="btn btn-outline-info st-pill" type="button" id="batch-check"><i class="fa-solid fa-heart-pulse me-1"></i> <?= h(te_t('check_trackers')) ?></button>
                <button class="btn btn-outline-info st-pill" type="button" id="batch-preview"><i class="fa-solid fa-code-compare me-1"></i> <?= h(te_t('preview')) ?></button>
                <button class="btn btn-outline-secondary st-pill" type="submit" name="action" value="batch_apply" id="batch-apply"><i class="fa-solid fa-play me-1"></i> <?= h(te_t('apply')) ?></button>
                <button class="btn btn-primary st-pill" type="submit" name="action" value="batch_zip"><i class="fa-solid fa-file-zipper me-1"></i> <?= h(te_t('download_zip')) ?></button>
            </div>
        </div>
    </form>

    <div class="st-card my-3">
        <div class="st-card__head">
            <span class="st-ico st-soft-info"><i class="fa-solid fa-plus"></i></span>
            <?= h(te_t('add_to_the_batch')) ?>
        </div>
        <div class="st-card__body">
            <form method="post" enctype="multipart/form-data" class="row g-2 align-items-end mb-3">
                <input type="hidden" name="action" value="batch_add_files">
                <input type="hidden" name="csrf" value="<?= h($batch['csrf']) ?>">
                <input type="hidden" name="batch" value="<?= h($batchToken) ?>">
                <div class="col"><input type="file" class="form-control" name="torrent[]" multiple required accept=".torrent,application/x-bittorrent"></div>
                <div class="col-auto"><button class="btn btn-outline-primary st-pill" type="submit"><i class="fa-solid fa-upload me-1"></i> <?= h(te_t('upload_files')) ?></button></div>
            </form>
            <label class="form-label" for="magnet-lines"><?= h(te_t('magnet_links_one_per_line')) ?></label>
            <textarea class="form-control te-mono" id="magnet-lines" rows="3" placeholder="magnet:?xt=urn:btih:…"></textarea>
            <button type="button" class="btn btn-outline-primary st-pill mt-2" id="magnet-go"><i class="fa-solid fa-magnet me-1"></i> <?= h(te_t('get_metadata')) ?></button>
            <div id="magnet-log" class="mt-2" aria-live="polite"></div>
        </div>
    </div>

<?php elseif (!$torrent): ?>
    <!-- ============ ШАГ 1: ЗАГРУЗКА ============ -->
    <form method="post" enctype="multipart/form-data" class="st-card">
        <input type="hidden" name="action" value="upload">
        <input type="hidden" name="post_key" value="<?= h(generate_post_check()) ?>">
        <div class="st-card__head">
            <span class="st-ico st-soft-info"><i class="fa-solid fa-upload"></i></span>
            <?= h(te_t('file_upload')) ?>
        </div>
        <div class="st-card__body">
            <div id="drop-zone" class="border rounded-4 p-4 text-center mb-3" style="border-style:dashed!important;cursor:pointer">
                <i class="fa-solid fa-cloud-arrow-up fa-2x mb-2 text-primary"></i>
                <div class="fw-semibold"><?= h(te_t('drag_a_torrent_here')) ?></div><div class="st-meta"><?= h(te_t('or_choose_file_s_below_one')) ?></div>
            </div>
            <label for="torrent" class="form-label"><?= h(te_t('torrent_file_s')) ?></label>
            <input type="file" class="form-control" id="torrent" name="torrent[]" multiple
                   accept=".torrent,application/x-bittorrent" required>
            <div class="st-meta mt-2">
                <i class="fa-solid fa-circle-info me-1"></i>
                <?= h(te_t('upload_limits', fmt_bytes(TE_MAX_UPLOAD), TE_BATCH_MAX_FILES)) ?>
            </div>
        </div>
        <div class="st-toolbar st-toolbar--bottom">
            <span></span>
            <button class="btn btn-primary st-pill" type="submit">
                <i class="fa-solid fa-pen-to-square me-1"></i> <?= h(te_t('open_in_the_editor')) ?>
            </button>
        </div>
    </form>

    <div class="st-card mt-3">
        <div class="st-card__head">
            <span class="st-ico st-soft-warning"><i class="fa-solid fa-magnet"></i></span>
            <?= h(te_t('magnet_link_torrent')) ?>
            <span class="ms-auto st-meta"><?= h(te_t('dht_udp_trackers_ut_metadata')) ?></span>
        </div>
        <div class="st-card__body">
            <label class="form-label" for="magnet-lines"><?= h(te_t('magnet_links_one_per_line')) ?></label>
            <textarea class="form-control te-mono" id="magnet-lines" rows="3" placeholder="magnet:?xt=urn:btih:…&amp;tr=udp://…"></textarea>
            <button type="button" class="btn btn-primary st-pill mt-2" id="magnet-go"><i class="fa-solid fa-cloud-arrow-down me-1"></i> <?= h(te_t('get_metadata')) ?></button>
            <div class="st-meta mt-2">
                <i class="fa-solid fa-circle-info me-1"></i>
                <?= h(te_t('the_server_finds_peers_itself_dht')) ?>
                <?= h(te_t('magnet_limits', TE_MAGNET_TIMEOUT)) ?>
                <?= h(te_t('private_releases_are_not_available_via')) ?>
            </div>
            <div id="magnet-log" class="mt-2" aria-live="polite"></div>
        </div>
    </div>

<?php else:
    $origHashes = $state['orig_hash'];
    $curHashes  = $torrent->getInfoHashes();
    $same       = $curHashes === $origHashes;
    $files      = $tinfo['files'];
    $verNames   = [1 => 'v1 · SHA-1', 2 => 'v2 · SHA-256'];
    $allTrk     = array_unique(array_merge(
        $torrent->getAnnounce() ? [$torrent->getAnnounce()] : [],
        ...$torrent->getAnnounceList()->toArray()
    ));
    try {
        $magnet = $torrent->getMagnetLink();
    } catch (Throwable) {
        $magnet = '';
    }
?>
    <!-- KPI -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-lg-3">
            <div class="st-kpi">
                <span class="st-ico st-soft-danger"><i class="fa-solid fa-list-check"></i></span>
                <div><div class="st-kpi__lbl"><?= h(te_t('files')) ?></div><div class="st-kpi__val"><?= count($files) ?></div></div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="st-kpi">
                <span class="st-ico st-soft-primary"><i class="fa-solid fa-hard-drive"></i></span>
                <div><div class="st-kpi__lbl"><?= h(te_t('size')) ?></div><div class="st-kpi__val"><?= h(fmt_bytes($tinfo['total'])) ?></div></div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="st-kpi">
                <span class="st-ico st-soft-warning"><i class="fa-solid fa-tower-broadcast"></i></span>
                <div><div class="st-kpi__lbl"><?= h(te_t('trackers_2')) ?></div><div class="st-kpi__val"><?= count($allTrk) ?></div></div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="st-kpi">
                <span class="st-ico st-soft-muted"><i class="fa-solid fa-lock"></i></span>
                <div><div class="st-kpi__lbl">Private</div><div class="st-kpi__val"><?= $torrent->isPrivate() ? 'On' : 'Off' ?></div></div>
            </div>
        </div>
    </div>

    <form method="post" id="editor" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="state" value="<?= h($stateToken) ?>">
        <div class="alert alert-info rounded-4 py-2" id="change-summary"><?= h(te_t('changes_in_the_form_will_be')) ?></div>

        <!-- Торрент -->
        <div class="st-card mb-3">
            <div class="st-card__head">
                <span class="st-ico st-soft-primary"><i class="fa-solid fa-magnet"></i></span>
                <?= h(te_t('torrent')) ?>
            </div>
            <div class="st-card__body">
                <div class="mb-3">
                    <label for="filename" class="form-label"><?= h(te_t('file_name_for_download')) ?></label>
                    <input type="text" class="form-control" id="filename" name="filename" value="<?= h($form['filename']) ?>">
                </div>
                <div class="st-rows">
                    <div class="st-row">
                        <span class="st-row__lbl"><i class="fa-solid fa-cubes"></i><?= h(te_t('format')) ?></span>
                        <span class="st-row__val">
                            <span class="st-badge st-soft-info"><?= h(te_version_label($tinfo['versions'])) ?></span>
                            <?php if ($tinfo['signed']): ?>
                                <span class="st-badge st-soft-warning ms-1"><i class="fa-solid fa-signature"></i> <?= h(te_t('signed')) ?></span>
                            <?php endif; ?>
                        </span>
                    </div>
                    <?php foreach ($curHashes as $ver => $hash): ?>
                    <div class="st-row">
                        <span class="st-row__lbl"><i class="fa-solid fa-fingerprint"></i>Info Hash <?= h($verNames[$ver] ?? (string) $ver) ?></span>
                        <span class="st-row__val te-hash"><?= h(fmt_hash($hash)) ?></span>
                    </div>
                    <?php endforeach; ?>
                    <div class="st-row">
                        <span class="st-row__lbl"><i class="fa-solid fa-code-compare"></i><?= h(te_t('state')) ?></span>
                        <span class="st-row__val">
                            <?php if ($same): ?>
                                <span class="st-badge st-soft-success"><i class="fa-solid fa-check"></i> <?= h(te_t('same_as_the_original')) ?></span>
                            <?php else: ?>
                                <span class="st-badge st-soft-warning"><i class="fa-solid fa-triangle-exclamation"></i> <?= h(te_t('hash_changed')) ?></span>
                            <?php endif; ?>
                        </span>
                    </div>
                    <?php if (!$same): foreach ($origHashes as $ver => $hash): ?>
                    <div class="st-row">
                        <span class="st-row__lbl"><i class="fa-solid fa-clock-rotate-left"></i><?= h(te_t('was')) ?> <?= h($verNames[$ver] ?? (string) $ver) ?></span>
                        <span class="st-row__val te-hash text-secondary"><?= h(fmt_hash($hash)) ?></span>
                    </div>
                    <?php endforeach; endif; ?>
                </div>
                <?php if ($magnet !== ''): ?>
                <div class="mt-3">
                    <label for="magnet" class="form-label"><?= h(te_t('magnet_link_from_the_saved_state')) ?></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-magnet"></i></span>
                        <input type="text" class="form-control te-mono" id="magnet" value="<?= h($magnet) ?>" readonly>
                        <button type="button" class="btn btn-outline-secondary" id="copy-magnet" title="<?= h(te_t('copy')) ?>">
                            <i class="fa-solid fa-copy"></i>
                        </button>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Трекеры -->
        <div class="st-card mb-3">
            <div class="st-card__head">
                <span class="st-ico st-soft-warning"><i class="fa-solid fa-tower-broadcast"></i></span>
                <?= h(te_t('trackers')) ?>
                <span class="ms-auto st-meta"><?= h(te_t('http_https_udp_availability_is_checked')) ?></span>
            </div>
            <div class="st-card__body">
                <div class="mb-3">
                    <label for="announce" class="form-label"><?= h(te_t('primary_announce')) ?></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-link"></i></span>
                        <input type="text" class="form-control" id="announce" name="announce" value="<?= h($form['announce']) ?>"
                               placeholder="https://tracker.example/announce?passkey=...">
                    </div>
                </div>

                <label class="form-label"><?= h(te_t('announce_list_tiers')) ?></label>
                <div id="tiers" class="d-grid gap-2">
                    <?php foreach ($form['tiers'] as $tier): ?>
                    <div class="te-tier">
                        <textarea class="form-control te-mono" name="tiers[]" rows="3"
                                  placeholder="<?= h(te_t('one_tracker_per_line')) ?>"><?= h($tier) ?></textarea>
                        <button type="button" class="btn btn-sm btn-outline-danger btn-del" title="<?= h(te_t('delete_tier')) ?>" data-del>
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary st-pill mt-3" id="add-tier">
                    <i class="fa-solid fa-plus me-1"></i> <?= h(te_t('add_tier')) ?>
                </button>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <button type="button" class="btn btn-sm btn-outline-secondary st-pill" id="dedupe-trackers"><?= h(te_t('remove_duplicates')) ?></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary st-pill" id="sort-trackers"><?= h(te_t('sort_urls')) ?></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary st-pill" id="replace-trackers"><?= h(te_t('bulk_replace')) ?></button>
                    <button type="button" class="btn btn-sm btn-outline-info st-pill" id="validate-trackers"><?= h(te_t('check_format')) ?></button>
                    <button type="button" class="btn btn-sm btn-outline-success st-pill" id="check-trackers" title="<?= h(te_t('udp_connect_scrape_bep_15_http')) ?>"><?= h(te_t('check_availability')) ?></button>
                </div>
                <div id="tracker-tool-result" class="st-meta mt-2" aria-live="polite"></div>
                <div class="st-meta mt-2">
                    <i class="fa-solid fa-circle-info me-1"></i>
                    <?= h(te_t('one_block_one_tier_lines_inside')) ?>
                </div>
            </div>
        </div>

        <!-- Метаданные -->
        <div class="st-card mb-3">
            <div class="st-card__head">
                <span class="st-ico st-soft-info"><i class="fa-solid fa-tags"></i></span>
                <?= h(te_t('metadata')) ?>
            </div>
            <div class="st-card__body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label for="created" class="form-label"><?= h(te_t('created_utc')) ?></label>
                        <input type="datetime-local" class="form-control" id="created" name="created" step="1"
                               value="<?= h($form['created']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label for="created_by" class="form-label"><?= h(te_t('created_by')) ?></label>
                        <input type="text" class="form-control" id="created_by" name="created_by"
                               value="<?= h($form['created_by']) ?>">
                    </div>
                    <div class="col-12">
                        <label for="comment" class="form-label"><?= h(te_t('comment')) ?></label>
                        <input type="text" class="form-control" id="comment" name="comment"
                               value="<?= h($form['comment']) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label"><?= h(te_t('piece_size')) ?></label>
                        <input type="text" class="form-control"
                               value="<?= h($tinfo['piece'] !== null ? fmt_bytes($tinfo['piece']) : '—') ?>" readonly>
                    </div>
                    <div class="col-md-4">
                        <label for="private" class="form-label">Private *</label>
                        <select class="form-select" id="private" name="private">
                            <option value="0" <?= $form['private'] === 0 ? 'selected' : '' ?>>Off</option>
                            <option value="1" <?= $form['private'] === 1 ? 'selected' : '' ?>><?= h(te_t('on_private')) ?></option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="name" class="form-label"><?= h(te_t($tinfo['is_dir'] ? 'release_name_dir' : 'file_name')) ?> *</label>
                        <input type="text" class="form-control" id="name" name="name" value="<?= h($form['name']) ?>"
                               <?= $tinfo['edit_name'] ? '' : 'readonly' ?>>
                    </div>
                    <div class="col-md-6">
                        <label for="url_list" class="form-label"><?= h(te_t('web_seeds_url_list_bep_19')) ?></label>
                        <textarea class="form-control te-mono" id="url_list" name="url_list" rows="3"
                                  placeholder="https://example.com/files/"><?= h($form['url_list']) ?></textarea>
                    </div>
                    <div class="col-md-6">
                        <label for="httpseeds" class="form-label"><?= h(te_t('http_seeds_httpseeds_bep_17')) ?></label>
                        <textarea class="form-control te-mono" id="httpseeds" name="httpseeds" rows="3"
                                  placeholder="https://example.com/seed.php"><?= h($form['httpseeds']) ?></textarea>
                    </div>
                </div>
                <div class="mt-3">
                    <button type="button" class="btn btn-sm btn-outline-warning st-pill" id="clear-metadata"><?= h(te_t('clear_optional_metadata')) ?></button>
                    <span class="st-meta ms-2"><?= h(te_t('comment_created_by_date_and_web')) ?></span>
                </div>
                <?php if (!$tinfo['edit_name']): ?>
                <div class="st-meta mt-2">
                    <i class="fa-solid fa-circle-info me-1"></i>
                    <?= h(te_t('in_a_single_file_v2_hybrid')) ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Файлы -->
        <div class="st-card mb-3">
            <div class="st-card__head">
                <span class="st-ico st-soft-success"><i class="fa-solid fa-folder-tree"></i></span>
                <?= h(te_t('files_2')) ?>
                <span class="st-badge st-soft-muted ms-1"><?= count($files) ?></span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-3" style="width:3rem">#</th>
                            <th><?= h(te_t('path')) ?> <?= $tinfo['edit_paths'] ? '*' : '' ?></th>
                            <th class="text-end pe-3" style="width:9rem"><?= h(te_t('size')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($files as $n => $file): ?>
                        <tr>
                            <td class="ps-3 text-secondary"><?= $n + 1 ?></td>
                            <td>
                                <?php if ($tinfo['edit_paths']): ?>
                                    <input type="text" class="form-control form-control-sm" name="files[<?= (int) $file['index'] ?>]"
                                           value="<?= h($form['files'][$file['index']] ?? $file['path']) ?>">
                                <?php else: ?>
                                    <span class="te-mono text-break"><?= h($file['path']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end pe-3 text-nowrap fw-semibold"><?= h(fmt_bytes($file['length'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="d-flex flex-wrap gap-2 p-3">
                <button type="button" class="btn btn-sm btn-outline-secondary st-pill" id="export-files-txt"><?= h(te_t('export_list_as_txt')) ?></button>
                <button type="button" class="btn btn-sm btn-outline-secondary st-pill" id="export-files-csv"><?= h(te_t('export_list_as_csv')) ?></button>
            </div>
            <div class="st-toolbar st-toolbar--bottom st-meta justify-content-start flex-column align-items-start">
                <span><i class="fa-solid fa-circle-info me-1"></i><?= h(te_t('changing_these_fields_changes_the_torrent')) ?></span>
                <?php if (!$tinfo['edit_paths']): ?>
                <span>
                    <i class="fa-solid fa-lock me-1"></i>
                    <?php if ($tinfo['v1_only']): ?>
                        <?= h(te_t('the_torrent_is_single_file_the')) ?>
                    <?php else: ?>
                        <?= h(te_t('paths_in_v2_hybrid_torrents_are')) ?>
                    <?php endif; ?>
                </span>
                <?php endif; ?>
            </div>
        </div>

        <div id="diff-preview" class="mb-3" aria-live="polite"></div>

        <!-- Панель действий -->
        <div class="st-submitbar">
            <span class="st-meta">
                <?php if ($same): ?>
                    <i class="fa-solid fa-check text-success me-1"></i><?= h(te_t('the_hash_matches_the_original')) ?>
                <?php else: ?>
                    <i class="fa-solid fa-triangle-exclamation text-warning me-1"></i><?= h(te_t('the_hash_differs_from_the_original')) ?>
                <?php endif; ?>
            </span>
            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-outline-danger st-pill" type="submit" name="action" value="reset"
                        formnovalidate onclick="return confirm(<?= h(json_encode(te_t('close_torrent_confirm'), JSON_UNESCAPED_UNICODE)) ?>)">
                    <i class="fa-solid fa-xmark me-1"></i> <?= h(te_t('close')) ?>
                </button>
                <?php if (!empty($state['batch'])): ?>
                <button class="btn btn-outline-secondary st-pill" type="submit" name="action" value="back_batch" formnovalidate
                        onclick="return confirm(<?= h(json_encode(te_t('back_to_batch_confirm'), JSON_UNESCAPED_UNICODE)) ?>)">
                    <i class="fa-solid fa-arrow-left me-1"></i> <?= h(te_t('to_the_batch')) ?>
                </button>
                <button class="btn btn-success st-pill" type="submit" name="action" value="save_batch">
                    <i class="fa-solid fa-floppy-disk me-1"></i> <?= h(te_t('save_to_the_batch')) ?>
                </button>
                <?php endif; ?>
                <button class="btn btn-outline-info st-pill" type="button" id="preview-btn">
                    <i class="fa-solid fa-code-compare me-1"></i> <?= h(te_t('preview')) ?>
                </button>
                <button class="btn btn-outline-secondary st-pill" type="submit" name="action" value="update">
                    <i class="fa-solid fa-rotate me-1"></i> <?= h(te_t('apply')) ?>
                </button>
                <button class="btn btn-primary st-pill" type="submit" name="action" value="download">
                    <i class="fa-solid fa-download me-1"></i> <?= h(te_t('download_torrent')) ?>
                </button>
            </div>
        </div>
    </form>

<script>
(() => {
    const box = document.getElementById('tiers');
    const addTier = () => {
        const row = document.createElement('div');
        row.className = 'te-tier';
        row.innerHTML =
            '<textarea class="form-control te-mono" name="tiers[]" rows="3" placeholder="' + teT('js_one_tracker_per_line') + '"></textarea>' +
            '<button type="button" class="btn btn-sm btn-outline-danger btn-del" title="' + teT('js_delete_tier') + '" data-del>' +
            '<i class="fa-solid fa-xmark"></i></button>';
        box.appendChild(row);
        row.querySelector('textarea').focus();
    };
    document.getElementById('add-tier').addEventListener('click', addTier);
    box.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-del]');
        if (!btn) return;
        btn.closest('.te-tier').remove();
        if (!box.children.length) addTier();
    });

    // Drag & Drop для первоначальной загрузки.
    const drop = document.getElementById('drop-zone');
    const uploadInput = document.getElementById('torrent');
    if (drop && uploadInput) {
        drop.addEventListener('click', () => uploadInput.click());
        ['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('bg-body-secondary'); }));
        ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove('bg-body-secondary'); }));
        drop.addEventListener('drop', e => { if (e.dataTransfer.files.length) { uploadInput.files = e.dataTransfer.files; drop.querySelector('.fw-semibold').textContent = uploadInput.files[0].name; } });
        uploadInput.addEventListener('change', () => { if (uploadInput.files.length) drop.querySelector('.fw-semibold').textContent = uploadInput.files[0].name; });
    }

    // Массовые операции над tracker URL.
    const trackerAreas = () => [...document.querySelectorAll('#tiers textarea[name="tiers[]"]')];
    const trackerResult = document.getElementById('tracker-tool-result');
    const allTrackerLines = () => {
        const primary = document.getElementById('announce');
        return [...(primary && primary.value.trim() ? [primary.value.trim()] : []), ...trackerAreas().flatMap(a => a.value.split(/\r?\n/).map(x => x.trim()).filter(Boolean))];
    };
    const writeTrackerLines = lines => {
        const primary = document.getElementById('announce');
        if (primary) primary.value = '';
        const areas = trackerAreas();
        if (!areas.length) addTier();
        trackerAreas().forEach((a, i) => { a.value = (lines.slice(i * 5, i * 5 + 5)).join('\n'); });
        const remaining = lines.slice(trackerAreas().length * 5);
        if (remaining.length) { addTier(); trackerAreas().at(-1).value = remaining.join('\n'); }
    };
    document.getElementById('dedupe-trackers')?.addEventListener('click', () => {
        const lines = allTrackerLines(); const unique = [...new Set(lines)];
        writeTrackerLines(unique); if (trackerResult) trackerResult.textContent = teT('js_duplicates_removed', lines.length - unique.length);
    });
    document.getElementById('sort-trackers')?.addEventListener('click', () => {
        const lines = allTrackerLines().sort((a,b) => a.localeCompare(b));
        writeTrackerLines(lines); if (trackerResult) trackerResult.textContent = teT('js_urls_sorted_alphabetically');
    });
    document.getElementById('replace-trackers')?.addEventListener('click', () => {
        const from = prompt(teT('js_what_to_replace')); if (from === null || from === '') return;
        const to = prompt(teT('js_replace_with_what')); if (to === null) return;
        let count = 0;
        const primary = document.getElementById('announce');
        if (primary && primary.value.includes(from)) { count += primary.value.split(from).length - 1; primary.value = primary.value.split(from).join(to); }
        trackerAreas().forEach(a => { count += a.value.split(from).length - 1; a.value = a.value.split(from).join(to); });
        if (trackerResult) trackerResult.textContent = teT('js_replacements_done', count);
    });
    document.getElementById('validate-trackers')?.addEventListener('click', () => {
        const urls = allTrackerLines();
        const bad = urls.filter(u => !/^(https?|udp):\/\/[^\s/]+/i.test(u));
        if (trackerResult) trackerResult.textContent = bad.length ? teT('js_bad_format', bad.length, bad.join(', ')) : teT('js_format_ok', urls.length);
    });

    // Реальная проверка доступности UDP-трекеров на сервере (BEP 15).
    document.getElementById('check-trackers')?.addEventListener('click', async (ev) => {
        const btn = ev.currentTarget, urls = [...new Set(allTrackerLines())];
        if (!urls.length) { trackerResult.textContent = teT('js_no_trackers_to_check'); return; }
        btn.disabled = true; trackerResult.textContent = teT('js_checking_trackers_udp_and_http_https_2');
        const fd = new FormData();
        fd.set('action', 'check_trackers');
        fd.set('state', document.querySelector('#editor input[name="state"]').value);
        fd.set('csrf', document.querySelector('#editor input[name="csrf"]').value);
        urls.forEach(u => fd.append('urls[]', u));
        try {
            const j = await window.TE.post(fd);
            if (j.ok) window.TE.renderTrackers(trackerResult, j.results); else trackerResult.textContent = j.error;
        } catch (e) { trackerResult.textContent = e.message; }
        btn.disabled = false;
    });

    // Предпросмотр: что изменится по сравнению с текущим состоянием торрента (без сохранения).
    const previewBox = document.getElementById('diff-preview'), editorForm = document.getElementById('editor');
    if (previewBox && editorForm) {
        editorForm.addEventListener('input', () => previewBox.replaceChildren());
        editorForm.addEventListener('change', () => previewBox.replaceChildren());
        document.getElementById('preview-btn')?.addEventListener('click', async (ev) => {
            const btn = ev.currentTarget; btn.disabled = true; previewBox.textContent = teT('js_calculating_changes_2');
            const fd = new FormData(editorForm); fd.set('action', 'preview');
            try { const j = await window.TE.post(fd); if (j.ok) window.TE.renderPreview(previewBox, j); else previewBox.textContent = j.error; }
            catch (e) { previewBox.textContent = e.message; }
            btn.disabled = false;
        });
    }

    // Экспорт списка файлов без обращения к серверу.
    const downloadText = (name, content, type) => { const a = document.createElement('a'); const url = URL.createObjectURL(new Blob([content], {type})); a.href = url; a.download = name; a.click(); URL.revokeObjectURL(url); };
    const fileRows = [...document.querySelectorAll('table tbody tr')].map(tr => {
        const input = tr.querySelector('input'); const cells = tr.querySelectorAll('td');
        return {path: input ? input.value : (cells[1]?.innerText.trim() || ''), size: cells[2]?.innerText.trim() || ''};
    });
    document.getElementById('export-files-txt')?.addEventListener('click', () => downloadText('torrent-files.txt', fileRows.map(x => `${x.path}\t${x.size}`).join('\n'), 'text/plain;charset=utf-8'));
    document.getElementById('export-files-csv')?.addEventListener('click', () => downloadText('torrent-files.csv', '\uFEFF' + [teT('js_path_size'), ...fileRows.map(x => `"${x.path.replace(/"/g,'""')}","${x.size.replace(/"/g,'""')}"`)].join('\n'), 'text/csv;charset=utf-8'));

    document.getElementById('clear-metadata')?.addEventListener('click', () => {
        if (!confirm(teT('js_clear_the_creation_date_created_by'))) return;
        ['created','created_by','comment','url_list','httpseeds'].forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });
    });

    // Автосохранение черновика в браузере (не PHP-сессия и не серверный файл).
    const editor = document.getElementById('editor');
    const summary = document.getElementById('change-summary');
    if (editor && summary) {
        let dirty = false;
        let saveTimer = null;
        const stateId = editor.querySelector('input[name="state"]')?.value || 'torrent-editor';
        const draftKey = 'torrent-editor-draft-' + stateId;
        const saveDraft = () => {
            const values = {};
            [...editor.elements].forEach(el => {
                if (!el.name || ['csrf','state','action'].includes(el.name)) return;
                if (el.type === 'checkbox' || el.type === 'radio') values[el.name] = el.checked;
                else values[el.name] = el.value;
            });
            try { localStorage.setItem(draftKey, JSON.stringify({savedAt: Date.now(), values})); } catch (_) {}
        };
        try {
            const draft = JSON.parse(localStorage.getItem(draftKey) || 'null');
            if (draft && draft.values && Date.now() - draft.savedAt < 86400000 && confirm(teT('js_a_local_draft_was_found_restore'))) {
                [...editor.elements].forEach(el => {
                    if (!el.name || !(el.name in draft.values) || ['csrf','state','action'].includes(el.name)) return;
                    if (el.type === 'checkbox' || el.type === 'radio') el.checked = !!draft.values[el.name];
                    else el.value = draft.values[el.name];
                });
                dirty = true;
                summary.textContent = teT('js_the_draft_was_restored_from_browser');
                summary.className = 'alert alert-warning rounded-4 py-2';
            }
        } catch (_) {}
        const markDirty = () => {
            dirty = true;
            summary.textContent = teT('js_there_are_unsaved_changes_the_draft');
            summary.className = 'alert alert-warning rounded-4 py-2';
            clearTimeout(saveTimer); saveTimer = setTimeout(saveDraft, 350);
        };
        editor.addEventListener('input', markDirty);
        editor.addEventListener('change', markDirty);
        editor.addEventListener('submit', () => { try { localStorage.removeItem(draftKey); } catch (_) {} dirty = false; });
        window.addEventListener('beforeunload', e => { if (dirty) { saveDraft(); e.preventDefault(); e.returnValue = ''; } });
    }

    const copyBtn = document.getElementById('copy-magnet');
    if (copyBtn) {
        copyBtn.addEventListener('click', async () => {
            const inp = document.getElementById('magnet');
            try { await navigator.clipboard.writeText(inp.value); }
            catch (_) { inp.select(); document.execCommand('copy'); }
            copyBtn.innerHTML = '<i class="fa-solid fa-check"></i>';
            setTimeout(() => { copyBtn.innerHTML = '<i class="fa-solid fa-copy"></i>'; }, 1200);
        });
    }
})();
</script>
<?php endif; ?>

</div>
<?php
if (TE_STANDALONE):
?>
</body>
</html>
<?php
elseif (function_exists('stdfoot')):
    stdfoot();
endif;
