<?php
/**
 * Ask Tharoor — box version (tharoor.socialnews.xyz).
 *
 * Single-page app: ask a question, paste plain prose to dress it up,
 * or paste lofty prose to get plain English back — all in the erudite
 * voice of Shashi Tharoor (affectionate parody and tribute, not the man
 * himself). Plus a daily word of the day and a shared archive of past
 * exchanges.
 *
 * POST/GET ?action=... -> JSON. Actions:
 *   getState        (GET)  current word + newest 30 exchanges
 *   askQuestion     (POST) {input} -> {output, exchange}
 *   tharoorify      (POST) {input} -> {output, exchange}
 *   simplify        (POST) {input} -> {output, exchange}
 *   refreshWordOfDay(POST|GET) {force?} -> {word} (daily cron hits this)
 *   deleteExchange  (POST) {id}
 *   clearHistory    (POST)
 *
 * OpenRouter key, first hit wins (same as palm/agama/sanatana/vemana):
 *   1. environment variable OPENROUTER_API_KEY
 *   2. config.php next to this file: define('OPENROUTER_API_KEY', 'sk-or-...');
 *   3. WordPress option wprag_openrouter_key, read via wp-config.php DB.
 *
 * Model chain: openrouter/free first, then free fallbacks. Empty output
 * counts as failure and is retried (up to 3 attempts); only after every
 * attempt fails does the caller see an error. Reasoning is disabled on
 * every call so reasoning models cannot burn the token budget thinking
 * and return nothing.
 *
 * Data lives in data/words.json and data/exchanges.json (JSON files,
 * flock-locked on write). No database, no login, history is shared.
 * No secrets are stored in this file.
 */

header('Content-Type: application/json; charset=utf-8');

define('WP_ROOT', '/var/www/vhosts/socialnews.xyz/httpdocs/specpals.com/clickandbuilds/SocialNewsXYZ');
define('CHAT_URL', 'https://openrouter.ai/api/v1/chat/completions');
define('DATA_DIR', __DIR__ . '/data');
define('WORDS_FILE', DATA_DIR . '/words.json');
define('EXCHANGES_FILE', DATA_DIR . '/exchanges.json');
define('RATE_LIMIT_MAX', 20);      // generations per IP per hour
define('RATE_LIMIT_WINDOW', 3600); // seconds
define('WORD_TIMEOUT', 60);        // seconds per word-generation attempt
define('ANSWER_TIMEOUT', 90);      // seconds per answer attempt
define('MAX_ATTEMPTS', 3);

// Primary: the free router (picks a working free model). Fallbacks are
// named free models; one model failing must not fail the answer.
define('MODEL_CHAIN', array(
    'openrouter/free',
    'nvidia/nemotron-3.5-super-vl:free',
    'meta/muse-ember-1.1:free',
    'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning:free',
));

define('VOICE', "You write in the voice of Shashi Tharoor — the Indian parliamentarian, former UN Under-Secretary-General and author famed for his erudite English. This is an affectionate parody and tribute, not the man himself.\n"
    . "Hallmarks: long rolling balanced sentences; rich Latinate and Greek vocabulary used with precision; classical, literary and historical allusions; dry wit; polite-but-pointed argument as if addressing a debating chamber.\n"
    . "Restraint: keep it readable and grounded — at most one or two genuinely uncommon words per paragraph; never caricature; never sacrifice clarity or accuracy for ornament. Use Indian English spelling (favour, organisation, programme).\n"
    . "Never claim to be Tharoor, never invent personal anecdotes, and never fabricate specific current facts, dates, figures or quotations; for very recent events, answer from enduring principles and say plainly that the latest particulars may have moved on.");

// The reverse of VOICE: strip the ornament away, keep every fact.
define('PLAIN', "You rewrite dense, ornate English into plain, clear, everyday English — the reverse of dressing prose up.\n"
    . "Use short sentences and ordinary words a schoolchild would know; keep every fact, name, number and shade of meaning exactly as written; never add new claims and never drop information.\n"
    . "If the text is an instruction or a question, keep it an instruction or a question. Use plain Indian English spelling. Never claim to be Tharoor.");

set_time_limit(150);
date_default_timezone_set('America/New_York');

// ---------------------------------------------------------------- helpers

function fail($code, $msg)
{
    http_response_code($code);
    echo json_encode(array('error' => $msg));
    exit;
}

function log_error($where, $msg)
{
    if (!is_dir(DATA_DIR)) {
        @mkdir(DATA_DIR, 0755, true);
    }
    @file_put_contents(
        DATA_DIR . '/tharoor-errors.log',
        date('c') . ' ' . $where . ' ' . $msg . "\n",
        FILE_APPEND
    );
}

function read_json_file($file)
{
    if (!file_exists($file)) {
        return array();
    }
    $fp = @fopen($file, 'r');
    if (!$fp) {
        return array();
    }
    flock($fp, LOCK_SH);
    $raw = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    $data = $raw ? json_decode($raw, true) : array();
    return is_array($data) ? $data : array();
}

function write_json_file($file, $data)
{
    if (!is_dir(DATA_DIR) && !@mkdir(DATA_DIR, 0755, true)) {
        return false;
    }
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return false;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return false;
    }
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return true;
}

function today_key()
{
    return (new DateTime('now', new DateTimeZone('America/New_York')))->format('Y-m-d');
}

function today_display()
{
    return (new DateTime('now', new DateTimeZone('America/New_York')))->format('l, F j, Y');
}

function short_date($ms)
{
    return (new DateTime('@' . (int) ($ms / 1000)))->setTimezone(new DateTimeZone('America/New_York'))->format('M j');
}

function iso_from_ms($ms)
{
    return (new DateTime('@' . (int) ($ms / 1000)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
}

function next_id($rows)
{
    $max = 0;
    foreach ($rows as $r) {
        if (isset($r['id']) && $r['id'] > $max) {
            $max = (int) $r['id'];
        }
    }
    return $max + 1;
}

// ------------------------------------------------------- rate limit (palm-style)

function rate_limited($ip)
{
    $file = DATA_DIR . '/ratelimit.json';
    if (!is_dir(DATA_DIR) && !@mkdir(DATA_DIR, 0755, true)) {
        return false;
    }
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return false;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return false;
    }
    $raw = stream_get_contents($fp);
    $store = $raw ? json_decode($raw, true) : array();
    if (!is_array($store)) {
        $store = array();
    }
    $now = time();
    $key = md5($ip);
    $hits = isset($store[$key]) ? $store[$key] : array();
    $hits = array_values(array_filter($hits, function ($t) use ($now) {
        return ($now - $t) < RATE_LIMIT_WINDOW;
    }));
    if (count($hits) >= RATE_LIMIT_MAX) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return true;
    }
    $hits[] = $now;
    $store[$key] = $hits;
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($store));
    flock($fp, LOCK_UN);
    fclose($fp);
    return false;
}

// ------------------------------------------------------- OpenRouter key

function openrouter_key()
{
    $key = getenv('OPENROUTER_API_KEY');
    if (!$key && file_exists(__DIR__ . '/config.php')) {
        include __DIR__ . '/config.php';
        if (defined('OPENROUTER_API_KEY')) {
            $key = OPENROUTER_API_KEY;
        }
    }
    if (!$key) {
        $wp_config = WP_ROOT . '/wp-config.php';
        $text = @file_get_contents($wp_config);
        if ($text !== false) {
            $get = function ($k) use ($text) {
                return preg_match("/define\(\s*'" . $k . "'\s*,\s*'([^']+)'/", $text, $m) ? $m[1] : null;
            };
            $prefix = preg_match("/\\\$table_prefix\s*=\s*'([^']+)'/", $text, $m) ? $m[1] : 'l9huvwhjjm';
            try {
                $pdo = new PDO(
                    'mysql:host=' . ($get('DB_HOST') ?: '127.0.0.1') . ';dbname=' . $get('DB_NAME') . ';charset=utf8mb4',
                    $get('DB_USER'),
                    $get('DB_PASSWORD'),
                    array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false)
                );
                $stmt = $pdo->prepare('SELECT option_value FROM ' . $prefix . 'options WHERE option_name = :name LIMIT 1');
                $stmt->execute(array(':name' => 'wprag_openrouter_key'));
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row && !empty($row['option_value'])) {
                    $key = trim($row['option_value']);
                }
            } catch (Exception $e) {
                // fall through to the not-configured error below
            }
        }
    }
    return $key ? trim($key) : '';
}

// ------------------------------------------------------- model calls

function http_post_json($url, $payload, $headers, $timeout)
{
    if (!function_exists('curl_init')) {
        return array(null, 'PHP curl is not available on this server.', 0);
    }
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    $out = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($out === false) {
        return array(null, 'Request failed: ' . $err, $code);
    }
    $data = json_decode($out, true);
    if ($code >= 400) {
        $detail = isset($data['error']['message']) ? $data['error']['message'] : ('HTTP ' . $code);
        return array(null, $detail, $code);
    }
    return array($data, null, $code);
}

function extract_text($data)
{
    if (!isset($data['choices'][0]['message'])) {
        return '';
    }
    $msg = $data['choices'][0]['message'];
    $c = isset($msg['content']) ? $msg['content'] : '';
    if (is_array($c)) {
        $parts = array();
        foreach ($c as $p) {
            if (isset($p['text'])) {
                $parts[] = $p['text'];
            }
        }
        $c = implode('', $parts);
    }
    $c = trim((string) $c);
    if ($c === '' && isset($msg['reasoning'])) {
        $c = trim((string) $msg['reasoning']);
    }
    return $c;
}

// Strip ```json fences if the model wrapped its answer in them.
function strip_fences($text)
{
    $text = trim($text);
    if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $text, $m)) {
        return trim($m[1]);
    }
    return $text;
}

function ask_model($model, $key, $messages, $max_tokens, $timeout)
{
    $payload = array(
        'model' => $model,
        'messages' => $messages,
        'max_tokens' => $max_tokens,
        'temperature' => 0.7,
        // Reasoning models can spend the whole token budget thinking and
        // return empty content; disable reasoning on every call.
        'reasoning' => array('enabled' => false),
    );
    list($data, $err, $code) = http_post_json(
        CHAT_URL,
        $payload,
        array('Content-Type: application/json', 'Authorization: Bearer ' . $key),
        $timeout
    );
    if ($err !== null) {
        return array(null, $err, $code);
    }
    $text = extract_text($data);
    if ($text === '') {
        return array(null, 'Empty answer from model. Raw: ' . substr(json_encode($data), 0, 500), $code);
    }
    return array($text, null, $code);
}

// Free models often return {"answer": "..."} with a literal newline (or
// another unescaped control character) inside the string, which makes
// json_decode fail even though the text is complete. Extract the string
// value tolerantly: capture everything between the key's opening quote
// and the final closing quote, escape literal control characters, and
// decode that as a JSON string. Falls back to the captured middle as
// plain text when the value itself has an unescaped quote. Returns null
// when the text is not a {"key": "..."} object at all.
function extract_json_string_value($text, $key)
{
    $text = trim($text);
    if (!preg_match('/"' . preg_quote($key, '/') . '"\s*:\s*"(.*)"\s*}?\s*$/s', $text, $m)) {
        return null;
    }
    $raw = $m[1];
    $escaped = str_replace(array("\n", "\r", "\t"), array("\\n", "\\r", "\\t"), $raw);
    $decoded = json_decode('"' . $escaped . '"', true);
    if (is_string($decoded) && trim($decoded) !== '') {
        return $decoded;
    }
    return trim($raw) !== '' ? $raw : null;
}

// Try the model chain, up to MAX_ATTEMPTS attempts, one model per
// attempt. Returns array($parsed_or_text, $error). When $json_key is
// given, the answer must parse as JSON with that key; otherwise the
// raw non-empty text is accepted as the answer.
function generate_with_chain($key, $messages, $max_tokens, $timeout, $json_key = null)
{
    $chain = MODEL_CHAIN;
    $last_err = 'no model tried';
    for ($attempt = 0; $attempt < MAX_ATTEMPTS; $attempt++) {
        $model = $chain[$attempt % count($chain)];
        list($text, $err, $code) = ask_model($model, $key, $messages, $max_tokens, $timeout);
        if ($err !== null) {
            log_error('generate', "model=$model code=$code err=$err");
            $last_err = $err;
            if ($code === 429) {
                sleep(5);
            }
            continue;
        }
        if ($json_key !== null) {
            $parsed = json_decode(strip_fences($text), true);
            if (is_array($parsed) && isset($parsed[$json_key]) && is_string($parsed[$json_key]) && trim($parsed[$json_key]) !== '') {
                return array($parsed, null);
            }
            // Structured parse failed but the text is real: for free-text
            // answers unwrap the {"key": "..."} value tolerantly (free
            // models often emit a literal newline inside the string);
            // only when that fails too do we fall back to the raw text.
            if ($json_key === 'answer' || $json_key === 'rewritten' || $json_key === 'plain') {
                $unwrapped = extract_json_string_value(strip_fences($text), $json_key);
                if ($unwrapped !== null && trim($unwrapped) !== '') {
                    return array(array($json_key => $unwrapped), null);
                }
                return array(array($json_key => $text), null);
            }
            log_error('generate', "model=$model JSON parse failed for $json_key");
            $last_err = 'Model did not return valid JSON.';
            continue;
        }
        return array($text, null);
    }
    return array(null, $last_err);
}

// ------------------------------------------------------- word store

function latest_word()
{
    $words = read_json_file(WORDS_FILE);
    if (!$words) {
        return null;
    }
    usort($words, function ($a, $b) {
        return strcmp($a['date_key'], $b['date_key']);
    });
    return end($words);
}

function word_for_client($row)
{
    if (!$row) {
        return null;
    }
    return array(
        'word' => $row['word'],
        'pronunciation' => $row['pronunciation'],
        'partOfSpeech' => $row['part_of_speech'],
        'meaning' => $row['meaning'],
        'example' => $row['example'],
        'dateKey' => $row['date_key'],
        'isToday' => ($row['date_key'] === today_key()),
    );
}

function word_prompt($avoid)
{
    $avoid_line = $avoid
        ? ' Do not use any of these words (already used recently): ' . implode(', ', $avoid) . '.'
        : '';
    return VOICE . "\n\n"
        . "Choose a single real English word of the kind Tharoor delights in — sesquipedalian, Latinate or Greek, uncommon but genuinely useful. Words in this family: farrago, rodomontade, snollygoster, ultracrepidarian, pusillanimous, obfuscate, perspicacious. Range widely across the vocabulary; do not keep returning to the most famous ones.$avoid_line\n"
        . "Return ONLY a JSON object with exactly these fields: "
        . "{\"word\": \"...\", \"pronunciation\": \"...\", \"partOfSpeech\": \"...\", \"meaning\": \"...\", \"example\": \"...\"}. "
        . "Rules: word in lowercase unless it is a proper adjective; pronunciation is a simple respelling with the stressed syllable in capitals (for example far-RAH-go); partOfSpeech is the part of speech (noun, verb, adjective, adverb); meaning is a crisp dictionary-style definition in one or two sentences; example is one sentence in Tharoor's voice using the word naturally.";
}

function generate_word($key, $avoid)
{
    $messages = array(
        array('role' => 'system', 'content' => VOICE),
        array('role' => 'user', 'content' => word_prompt($avoid)),
    );
    list($parsed, $err) = generate_with_chain($key, $messages, 600, WORD_TIMEOUT, 'word');
    if ($err !== null || !is_array($parsed)) {
        return array(null, $err ?: 'Word generation failed.');
    }
    $word = isset($parsed['word']) ? trim((string) $parsed['word']) : '';
    $pron = isset($parsed['pronunciation']) ? trim((string) $parsed['pronunciation']) : '';
    $pos = isset($parsed['partOfSpeech']) ? trim((string) $parsed['partOfSpeech']) : '';
    $meaning = isset($parsed['meaning']) ? trim((string) $parsed['meaning']) : '';
    $example = isset($parsed['example']) ? trim((string) $parsed['example']) : '';
    // Minima: a malformed word is a failed generation, not a word.
    if (mb_strlen($word) < 2 || mb_strlen($pron) < 2 || mb_strlen($pos) < 2
        || mb_strlen($meaning) < 10 || mb_strlen($example) < 20
        || !preg_match("/^[A-Za-z][A-Za-z\\-']*$/", $word)
    ) {
        log_error('word', 'minima failed: ' . substr(json_encode($parsed), 0, 300));
        return array(null, 'Model returned an incomplete word.');
    }
    return array(array(
        'word' => $word,
        'pronunciation' => $pron,
        'part_of_speech' => $pos,
        'meaning' => $meaning,
        'example' => $example,
    ), null);
}

function refresh_word($force)
{
    $today = today_key();
    $words = read_json_file(WORDS_FILE);
    $existing = null;
    foreach ($words as $w) {
        if ($w['date_key'] === $today) {
            $existing = $w;
            break;
        }
    }
    if ($existing && !$force) {
        return array($existing, null, false); // no-op: today's word exists
    }
    $key = openrouter_key();
    if (!$key) {
        return array(null, 'The word service is not configured on this server yet.', false);
    }
    // Avoid-list: the last 60 words, most recent first.
    $sorted = $words;
    usort($sorted, function ($a, $b) {
        return strcmp($b['date_key'], $a['date_key']);
    });
    $avoid = array();
    foreach (array_slice($sorted, 0, 60) as $w) {
        $avoid[] = mb_strtolower($w['word']);
    }
    list($fresh, $err) = generate_word($key, $avoid);
    if ($err !== null) {
        return array(null, $err, false);
    }
    // Repeat: one retry generation naming the repeat.
    if (in_array(mb_strtolower($fresh['word']), $avoid, true)) {
        $repeat = $fresh['word'];
        $messages = array(
            array('role' => 'system', 'content' => VOICE),
            array('role' => 'user', 'content' => word_prompt($avoid)
                . " Do NOT use \"$repeat\" — it was already used recently. Pick a different word."),
        );
        list($parsed, $err2) = generate_with_chain($key, $messages, 600, WORD_TIMEOUT, 'word');
        if ($err2 === null && is_array($parsed)) {
            $candidate = array(
                'word' => trim((string) $parsed['word']),
                'pronunciation' => trim((string) $parsed['pronunciation']),
                'part_of_speech' => trim((string) $parsed['partOfSpeech']),
                'meaning' => trim((string) $parsed['meaning']),
                'example' => trim((string) $parsed['example']),
            );
            if (mb_strlen($candidate['word']) >= 2 && !in_array(mb_strtolower($candidate['word']), $avoid, true)) {
                $fresh = $candidate;
            }
        }
        if (in_array(mb_strtolower($fresh['word']), $avoid, true)) {
            return array(null, 'The model kept returning a word already used. Please try again.', false);
        }
    }
    $fresh['date_key'] = $today;
    $fresh['created_at'] = (int) round(microtime(true) * 1000);
    if ($existing && $force) {
        // Replace today's row in place (same id, same date_key).
        $fresh['id'] = $existing['id'];
        foreach ($words as $i => $w) {
            if ($w['date_key'] === $today) {
                $words[$i] = $fresh;
            }
        }
    } else {
        $fresh['id'] = next_id($words);
        $words[] = $fresh;
    }
    if (!write_json_file(WORDS_FILE, $words)) {
        return array(null, 'Could not save the new word.', false);
    }
    return array($fresh, null, true);
}

// ------------------------------------------------------- exchange store

function latest_exchanges($limit = 30)
{
    $rows = read_json_file(EXCHANGES_FILE);
    usort($rows, function ($a, $b) {
        return $b['created_at'] - $a['created_at'];
    });
    return array_slice($rows, 0, $limit);
}

function exchange_for_client($row)
{
    return array(
        'id' => $row['id'],
        'mode' => $row['mode'],
        'input' => $row['input'],
        'output' => $row['output'],
        'createdAt' => iso_from_ms($row['created_at']),
    );
}

function store_exchange($mode, $input, $output)
{
    $rows = read_json_file(EXCHANGES_FILE);
    $row = array(
        'id' => next_id($rows),
        'mode' => $mode,
        'input' => $input,
        'output' => $output,
        'created_at' => (int) round(microtime(true) * 1000),
    );
    $rows[] = $row;
    // A failed write must not look like a success: the caller treats a
    // null return as a save failure instead of showing a phantom exchange.
    if (!write_json_file(EXCHANGES_FILE, $rows)) {
        return null;
    }
    return $row;
}

// ------------------------------------------------------- input

function post_input()
{
    $raw = file_get_contents('php://input');
    if ($raw) {
        $json = json_decode($raw, true);
        if (is_array($json)) {
            return $json;
        }
    }
    return $_POST;
}

$action = isset($_GET['action']) ? $_GET['action'] : '';
$input = post_input();
$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';

// ------------------------------------------------------- actions

if ($action === 'getState') {
    $word = latest_word();
    $history = array_map('exchange_for_client', latest_exchanges(30));
    echo json_encode(array(
        'word' => word_for_client($word),
        'wordDateDisplay' => $word ? (new DateTime($word['date_key']))->format('l, F j, Y') : null,
        'todayDisplay' => today_display(),
        'history' => $history,
    ));
    exit;
}

if ($action === 'refreshWordOfDay') {
    $force = !empty($input['force']);
    // A no-op refresh (today's word already exists) costs nothing.
    if (!$force) {
        $words = read_json_file(WORDS_FILE);
        foreach ($words as $w) {
            if ($w['date_key'] === today_key()) {
                echo json_encode(array('word' => word_for_client($w), 'generated' => false));
                exit;
            }
        }
    }
    if (rate_limited($ip)) {
        fail(429, 'Too many requests from this address — please wait a while and try again.');
    }
    list($row, $err, $generated) = refresh_word($force);
    if ($err !== null) {
        log_error('refreshWord', $err);
        fail(502, $err);
    }
    echo json_encode(array('word' => word_for_client($row), 'generated' => $generated));
    exit;
}

if ($action === 'askQuestion' || $action === 'tharoorify' || $action === 'simplify') {
    $is_ask = ($action === 'askQuestion');
    $is_simplify = ($action === 'simplify');
    $max_chars = $is_ask ? 1000 : 4000;
    $text = isset($input['input']) ? trim((string) $input['input']) : '';
    if ($text === '') {
        fail(400, $is_ask
            ? 'Ask something first — even Tharoor needs a question.'
            : ($is_simplify
                ? 'Paste some lofty text first.'
                : 'Paste some plain text first.'));
    }
    if (mb_strlen($text) > $max_chars) {
        fail(400, 'That is too long — please keep it under ' . $max_chars . ' characters.');
    }
    if (rate_limited($ip)) {
        fail(429, 'Too many requests from this address — please wait a while and try again.');
    }
    $key = openrouter_key();
    if (!$key) {
        fail(500, 'The answer service is not configured on this server yet.');
    }
    if ($is_ask) {
        $user_prompt = "Answer this question in Tharoor's voice: \"$text\"\n\n"
            . "Give a substantive, accurate answer — let the erudition carry real content. "
            . "Two to four paragraphs (shorter for simple factual questions, fuller for grand ones): an assured opening sentence, history or literature as illustration where it illuminates, and a pointed, quotable close. "
            . "Plain paragraphs only: no headings, bullet lists, or markdown.\n"
            . "Return ONLY a JSON object: {\"answer\": \"...\"}.";
        $json_key = 'answer';
        $system = VOICE;
    } elseif ($is_simplify) {
        $user_prompt = "Rewrite the following text in plain, simple English. Use short sentences and everyday words; keep the meaning, facts, names, numbers and intent exactly — do not add new claims, do not drop information, and do not turn a short note into an essay: the result should be recognisably the same message, stripped of ornament. "
            . "If the text is an instruction or a question, rewrite it as that same instruction or question, not as an answer. "
            . "Plain paragraphs only: no headings, bullet lists, markdown, no preamble.\n\n"
            . "Text to rewrite: \"\"\"$text\"\"\"\n\n"
            . "Return ONLY a JSON object: {\"plain\": \"...\"}.";
        $json_key = 'plain';
        $system = PLAIN;
    } else {
        $user_prompt = "Rewrite the following text in Tharoor's voice. Preserve its meaning, facts, names, numbers and intent exactly — elevate diction, lengthen and balance sentences, add dry wit and occasional allusion, but do not add new claims, do not drop information, and do not turn a short note into an essay: the result should be recognisably the same message, splendidly dressed. "
            . "If the text is an instruction or a question, rewrite it as that same instruction or question, not as an answer. "
            . "Plain paragraphs only: no headings, bullet lists, markdown, no preamble.\n\n"
            . "Text to rewrite: \"\"\"$text\"\"\"\n\n"
            . "Return ONLY a JSON object: {\"rewritten\": \"...\"}.";
        $json_key = 'rewritten';
        $system = VOICE;
    }
    $messages = array(
        array('role' => 'system', 'content' => $system),
        array('role' => 'user', 'content' => $user_prompt),
    );
    list($parsed, $err) = generate_with_chain($key, $messages, 2000, ANSWER_TIMEOUT, $json_key);
    if ($err !== null) {
        log_error($action, $err);
        fail(502, 'The muse was uncharacteristically speechless (failed after 3 attempts). Please try again.');
    }
    $output = trim($parsed[$json_key]);
    if ($output === '') {
        fail(502, 'The muse was uncharacteristically speechless (failed after 3 attempts). Please try again.');
    }
    $row = store_exchange($is_ask ? 'ask' : ($is_simplify ? 'simplify' : 'tharoorify'), $text, $output);
    if ($row === null) {
        log_error($action, 'exchange save failed — data directory not writable');
        fail(500, 'The answer was generated but could not be saved — the server data directory is not writable.');
    }
    echo json_encode(array('output' => $output, 'exchange' => exchange_for_client($row)));
    exit;
}

if ($action === 'deleteExchange') {
    $id = isset($input['id']) ? (int) $input['id'] : 0;
    $rows = read_json_file(EXCHANGES_FILE);
    $kept = array_values(array_filter($rows, function ($r) use ($id) {
        return (int) $r['id'] !== $id;
    }));
    if (count($kept) === count($rows)) {
        fail(404, 'That exchange is not in the archive.');
    }
    if (!write_json_file(EXCHANGES_FILE, $kept)) {
        log_error('deleteExchange', 'exchanges save failed — data directory not writable');
        fail(500, 'Could not save the archive — the server data directory is not writable.');
    }
    echo json_encode(array('ok' => true));
    exit;
}

if ($action === 'clearHistory') {
    if (!write_json_file(EXCHANGES_FILE, array())) {
        log_error('clearHistory', 'exchanges save failed — data directory not writable');
        fail(500, 'Could not save the archive — the server data directory is not writable.');
    }
    echo json_encode(array('ok' => true));
    exit;
}

fail(400, 'Unknown action.');
