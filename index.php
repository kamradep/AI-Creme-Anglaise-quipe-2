<?php
declare(strict_types=1);

require_once __DIR__ . '/security.php';

load_env_file(__DIR__ . '/.env');

ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'httponly' => true,
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
]);
session_start();
send_security_headers();

const MAX_MESSAGE_BYTES = 12000;

function escape_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function history_file(): string
{
    $directory = getenv('CHAT_HISTORY_DIR') ?: sys_get_temp_dir() . '/ai-creme-anglaise-chat';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Impossible de créer le dossier de l’historique.');
    }

    return $directory . '/' . hash('sha256', session_id()) . '.json';
}

function conversation_title(array $messages): string
{
    foreach ($messages as $message) {
        if (($message['role'] ?? '') === 'user' && is_string($message['content'] ?? null)) {
            $title = trim(preg_replace('/\s+/u', ' ', $message['content']) ?? '');
            if ($title !== '') {
                return mb_strlen($title) > 36 ? mb_substr($title, 0, 35) . '…' : $title;
            }
        }
    }
    return 'Nouvelle discussion';
}

function create_empty_conversation(): array
{
    return [
        'id' => bin2hex(random_bytes(8)),
        'title' => 'Nouvelle discussion',
        'updated_at' => time(),
        'messages' => [],
    ];
}

function read_store(): array
{
    $path = history_file();
    if (!is_file($path)) {
        $conv = create_empty_conversation();
        return ['active_id' => $conv['id'], 'conversations' => [$conv['id'] => $conv]];
    }

    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Impossible de lire l’historique de cette conversation.');
    }

    try {
        $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('Le fichier d’historique JSON est invalide.', 0, $exception);
    }

    if (!is_array($data)) {
        throw new RuntimeException('Le format de l’historique JSON est invalide.');
    }

    // Migration depuis l'ancien format (liste plate de messages)
    if (isset($data[0]['role']) || $data === []) {
        $conv = create_empty_conversation();
        $conv['messages'] = $data;
        $conv['title'] = conversation_title($data);
        return ['active_id' => $conv['id'], 'conversations' => [$conv['id'] => $conv]];
    }

    if (!isset($data['active_id'], $data['conversations']) || !is_array($data['conversations']) || $data['conversations'] === []) {
        $conv = create_empty_conversation();
        return ['active_id' => $conv['id'], 'conversations' => [$conv['id'] => $conv]];
    }

    if (!isset($data['conversations'][$data['active_id']])) {
        $data['active_id'] = (string) array_key_first($data['conversations']);
    }

    return $data;
}

function save_store(array $store): void
{
    try {
        $json = json_encode(
            $store,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    } catch (JsonException $exception) {
        throw new RuntimeException('Impossible de convertir l’historique en JSON.', 0, $exception);
    }

    $path = history_file();
    if (file_put_contents($path, $json . PHP_EOL, LOCK_EX) === false) {
        throw new RuntimeException('Impossible d’enregistrer l’historique de cette conversation.');
    }
    if (!chmod($path, 0600)) {
        throw new RuntimeException('Impossible de protéger le fichier d’historique.');
    }
}

function read_history(): array
{
    $store = read_store();
    $activeId = $store['active_id'];
    $messages = $store['conversations'][$activeId]['messages'] ?? [];
    if (!is_array($messages)) {
        throw new RuntimeException('Le format de l’historique JSON est invalide.');
    }

    foreach ($messages as $message) {
        if (
            !is_array($message)
            || !isset($message['role'], $message['content'])
            || !in_array($message['role'], ['user', 'assistant'], true)
            || !is_string($message['content'])
        ) {
            throw new RuntimeException('Un message de l’historique JSON est invalide.');
        }
    }

    return $messages;
}

function save_history(array $history): void
{
    $store = read_store();
    $activeId = $store['active_id'];
    $store['conversations'][$activeId]['messages'] = $history;
    $store['conversations'][$activeId]['title'] = conversation_title($history);
    $store['conversations'][$activeId]['updated_at'] = time();
    save_store($store);
}

function preprocess_message(string $message): string
{
    $message = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message) ?? '');
    if ($message === '') {
        throw new InvalidArgumentException('Écrivez un message avant de l’envoyer.');
    }
    if (strlen($message) > MAX_MESSAGE_BYTES) {
        throw new InvalidArgumentException('Le message est trop long (maximum 12 000 octets).');
    }

    return $message;
}

function call_chat_api(
    string $url,
    array $messages,
    string $model = '',
    float $temperature = 0.7,
    int $maxTokens = 350,
    int $timeoutSeconds = 20,
    ?string $apiKey = null
): string {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('L’extension PHP cURL est nécessaire pour contacter le chatbot.');
    }

    $isGeminiNative = str_contains($url, 'generativelanguage.googleapis.com') && str_contains($url, ':generateContent');
    $headers = ['Content-Type: application/json', 'Accept: application/json'];

    if ($isGeminiNative) {
        $systemText = '';
        $contents = [];
        foreach ($messages as $msg) {
            if (($msg['role'] ?? '') === 'system') {
                $systemText .= ($systemText !== '' ? "\n" : '') . (string) ($msg['content'] ?? '');
                continue;
            }
            $contents[] = [
                'role' => ($msg['role'] ?? '') === 'assistant' ? 'model' : 'user',
                'parts' => [['text' => (string) ($msg['content'] ?? '')]],
            ];
        }
        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $systemText]],
            ],
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => $temperature,
                'maxOutputTokens' => $maxTokens,
            ],
        ];
        if ($apiKey) {
            $headers[] = 'x-goog-api-key: ' . $apiKey;
        }
    } else {
        $payload = [
            'messages' => $messages,
            'temperature' => $temperature,
            'max_tokens' => $maxTokens,
        ];
        if ($model !== '') {
            $payload['model'] = $model;
        }

        $reasoningEffort = getenv('CHAT_REASONING_EFFORT');
        if (is_string($reasoningEffort) && $reasoningEffort !== '') {
            $payload['reasoning_effort'] = $reasoningEffort;
        }

        if ($apiKey) {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
    }

    try {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('Impossible de préparer la requête du chatbot.', 0, $exception);
    }

    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Impossible d’initialiser la connexion au chatbot.');
    }

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeoutSeconds,
    ]);

    set_time_limit(120);
    $responseBody = curl_exec($curl);
    $curlError = curl_error($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

    if ($responseBody === false) {
        throw new RuntimeException('Connexion au chatbot impossible : ' . $curlError);
    }
    if ($status < 200 || $status >= 300) {
        $errorDetail = '';
        $decodedError = json_decode((string) $responseBody, true);
        if (is_array($decodedError) && isset($decodedError['error']['message'])) {
            $errorDetail = ' (' . $decodedError['error']['message'] . ')';
        }
        throw new RuntimeException('Le serveur du chatbot a répondu avec le code HTTP ' . $status . $errorDetail . '.');
    }

    try {
        $response = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('Le serveur du chatbot a renvoyé un JSON invalide.', 0, $exception);
    }

    $reply = $response['candidates'][0]['content']['parts'][0]['text']
        ?? $response['choices'][0]['message']['content']
        ?? $response['choices'][0]['text']
        ?? $response['reply']
        ?? $response['response']
        ?? $response['message']['content']
        ?? null;

    if (!is_string($reply) || trim($reply) === '') {
        throw new RuntimeException('La réponse du serveur ne contient aucun message exploitable.');
    }

    return trim($reply);
}

function call_python_guard(string $guardPrompt, string $guardInput): string
{
    $pythonBin = getenv('CHAT_PYTHON_BIN') ?: 'python3';
    $scriptPath = __DIR__ . '/run_1.7B.py';
    if (!is_file($scriptPath)) {
        throw new RuntimeException('Script de garde Python introuvable.');
    }

    $payload = json_encode([
        'system' => $guardPrompt,
        'user' => $guardInput,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open(
        [$pythonBin, $scriptPath, '--guard'],
        $descriptors,
        $pipes,
        __DIR__
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Impossible de démarrer le garde-fou Python.');
    }

    fwrite($pipes[0], $payload);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0 || !is_string($stdout) || trim($stdout) === '') {
        throw new RuntimeException('Le garde-fou Python a échoué.');
    }

    return trim($stdout);
}

function request_chatbot(array $history, string $mode = 'api'): string
{
    $configPath = __DIR__ . '/config.php';
    $config = is_file($configPath) ? require $configPath : [];
    if (!is_array($config)) {
        $config = [];
    }

    $urlSetting = $mode === 'local' ? 'CHAT_LOCAL_API_URL' : 'CHAT_API_URL';
    $url = !empty($config[$urlSetting]) ? (string) $config[$urlSetting] : getenv($urlSetting);
    if (!$url) {
        throw new RuntimeException('Configurez ' . $urlSetting . ' pour utiliser ce mode.');
    }

    $apiKey = null;
    if ($mode === 'api') {
        $rawKey = !empty($config['CHAT_API_KEY']) ? (string) $config['CHAT_API_KEY'] : getenv('CHAT_API_KEY');
        if (is_string($rawKey) && $rawKey !== '') {
            $apiKey = $rawKey;
        }
    }

    $lastUserMessage = '';
    for ($i = count($history) - 1; $i >= 0; $i--) {
        if (($history[$i]['role'] ?? '') === 'user') {
            $lastUserMessage = (string) $history[$i]['content'];
            break;
        }
    }

    $inputAnalysis = analyze_user_input($lastUserMessage);
    $recentHistory = array_slice($history, -MAX_HISTORY_TURNS_FOR_API);
    $messages = array_merge(
        [[
            'role' => 'system',
            'content' => build_system_prompt($inputAnalysis),
        ]],
        $recentHistory
    );

    $modelSetting = $mode === 'local' ? 'CHAT_LOCAL_MODEL' : 'CHAT_API_MODEL';
    $model = !empty($config[$modelSetting]) ? (string) $config[$modelSetting] : (string) (getenv($modelSetting) ?: '');
    if ($mode === 'api' && $model === '') {
        $model = 'gpt-4o-mini';
    }
    $maxTokens = (int) (getenv('CHAT_API_MAX_TOKENS') ?: 350);
    $rawReply = call_chat_api($url, $messages, $model, 0.7, $maxTokens, 20, $apiKey);

    // Protection 1 : post-traitement déterministe après la réponse brute de l'API
    $layer1 = postprocess_api_response($rawReply, $inputAnalysis, $history);
    $candidateReply = $layer1['text'];

    // Protection 2 : audit par l'IA garde-fou après la réponse de l'IA
    $guardEnabled = getenv('CHAT_GUARD_ENABLED') !== '0';
    $guardAlways = getenv('CHAT_GUARD_ALWAYS') === '1';
    if ($guardEnabled && (!$layer1['diverted'] || $guardAlways)) {
        $guardUrl = getenv('CHAT_GUARD_API_URL') ?: $url;
        $guardModel = getenv('CHAT_GUARD_MODEL') ?: $model;
        $usePythonGuard = getenv('CHAT_GUARD_PYTHON') === '1';

        $guardCaller = static function (string $guardPrompt, string $guardInput) use ($usePythonGuard, $guardUrl, $guardModel, $apiKey): string {
            if ($usePythonGuard) {
                return call_python_guard($guardPrompt, $guardInput);
            }
            return call_chat_api($guardUrl, [
                ['role' => 'system', 'content' => $guardPrompt],
                ['role' => 'user', 'content' => $guardInput],
            ], $guardModel, 0.1, 140, 12, $apiKey);
        };

        $candidateReply = guard_response_with_ai(
            $lastUserMessage,
            $candidateReply,
            $inputAnalysis,
            $history,
            $guardCaller
        );
    }

    return $candidateReply;
}

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$selectedMode = $_SESSION['chat_mode'] ?? 'api';
$error = $_SESSION['chat_error'] ?? '';
unset($_SESSION['chat_error']);
$replyReceived = false;
$showReplyAnimation = $_SERVER['REQUEST_METHOD'] === 'GET'
    && ($_GET['replied'] ?? '') === '1';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($postedToken) || !hash_equals($_SESSION['csrf_token'], $postedToken)) {
        $error = 'Le formulaire a expiré. Rechargez la page et réessayez.';
    } elseif (isset($_POST['clear'])) {
        try {
            $store = read_store();
            $activeMessages = $store['conversations'][$store['active_id']]['messages'] ?? [];
            if ($activeMessages !== []) {
                $newConv = create_empty_conversation();
                $store['conversations'][$newConv['id']] = $newConv;
                $store['active_id'] = $newConv['id'];
                save_store($store);
            }
        } catch (RuntimeException $exception) {
            $error = $exception->getMessage();
        }
    } elseif (isset($_POST['switch_conversation'])) {
        $targetId = $_POST['switch_conversation'];
        if (is_string($targetId)) {
            try {
                $store = read_store();
                if (isset($store['conversations'][$targetId])) {
                    $store['active_id'] = $targetId;
                    save_store($store);
                }
            } catch (RuntimeException $exception) {
                $error = $exception->getMessage();
            }
        }
    } elseif (isset($_POST['delete_conversation'])) {
        $targetId = $_POST['delete_conversation'];
        if (is_string($targetId)) {
            try {
                $store = read_store();
                unset($store['conversations'][$targetId]);
                if ($store['conversations'] === []) {
                    $newConv = create_empty_conversation();
                    $store['conversations'][$newConv['id']] = $newConv;
                    $store['active_id'] = $newConv['id'];
                } elseif ($store['active_id'] === $targetId) {
                    $store['active_id'] = (string) array_key_first($store['conversations']);
                }
                save_store($store);
            } catch (RuntimeException $exception) {
                $error = $exception->getMessage();
            }
        }
    } else {
        $postedMode = $_POST['mode'] ?? 'api';
        if (!is_string($postedMode) || !in_array($postedMode, ['api', 'local'], true)) {
            $error = 'Choisissez un mode de discussion valide.';
        } else {
            $selectedMode = $postedMode;
            $_SESSION['chat_mode'] = $selectedMode;
            try {
                check_rate_limit();
                $history = read_history();
                $userMessage = $_POST['message'] ?? '';
                if (!is_string($userMessage)) {
                    throw new InvalidArgumentException('Le format du message est invalide.');
                }

                $history[] = ['role' => 'user', 'content' => preprocess_message($userMessage)];
                save_history($history);

                try {
                    $reply = request_chatbot($history, $selectedMode);
                    $history[] = ['role' => 'assistant', 'content' => $reply];
                    save_history($history);
                    $replyReceived = true;
                } catch (RuntimeException $exception) {
                    $error = $exception->getMessage();
                }
            } catch (RuntimeException $exception) {
                $error = $exception->getMessage();
            } catch (InvalidArgumentException $exception) {
                $error = $exception->getMessage();
            }
        }
    }

    $isAjax = isset($_POST['ajax']) || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => $error === '',
            'reply' => $reply ?? null,
            'error' => $error !== '' ? $error : null,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($error !== '') {
        $_SESSION['chat_error'] = $error;
    }
    $redirect = strtok($_SERVER['REQUEST_URI'], '?');
    header('Location: ' . $redirect . ($replyReceived ? '?replied=1' : ''));
    exit;
}

try {
    $store = read_store();
    $activeConversationId = $store['active_id'];
    $conversations = $store['conversations'];
    uasort($conversations, static fn(array $a, array $b): int => ($b['updated_at'] ?? 0) <=> ($a['updated_at'] ?? 0));
    $history = read_history();
} catch (RuntimeException $exception) {
    $activeConversationId = '';
    $conversations = [];
    $history = [];
    $error = $exception->getMessage();
}
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chatbot</title>
    <style>
        :root { color-scheme: light; font-family: system-ui, sans-serif; color: #302d27; background: #f3f0e5; --burgundy: #70263b; --burgundy-dark: #4e192c; --khaki: #b7ad79; --khaki-light: #f2efdf; --khaki-border: #d8d1b3; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: #f3f0e5; }
        button, textarea { font: inherit; }
        .chat { position: fixed; right: 24px; bottom: 24px; width: min(360px, calc(100vw - 32px)); height: min(540px, calc(100vh - 48px)); display: flex; flex-direction: column; overflow: hidden; background: #fff; border: 1px solid var(--khaki-border); border-radius: 18px; box-shadow: 0 10px 34px #30291b20; }
        .chat-header { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 10px; padding: 14px 15px 10px; color: #fff; background: var(--burgundy); border-bottom: 1px solid var(--burgundy-dark); }
        .brand { display: flex; align-items: center; gap: 10px; min-width: 0; }
        .avatar-art { display: block; width: 56px; height: 56px; flex: 0 0 56px; object-fit: contain; transform-origin: center bottom; }
        .heading { flex: 1; min-width: 0; }
        h1 { margin: 0; color: #fff; font-size: .98rem; font-weight: 650; }
        .subtitle { display: flex; align-items: center; gap: 6px; margin: 3px 0 0; color: #f2eadc; font-size: .76rem; }
        .status-dot { width: 7px; height: 7px; border-radius: 50%; background: var(--khaki); }
        .header-controls { grid-column: 2; grid-row: 1; display: flex; align-items: center; gap: 4px; }
        .header-controls form { margin: 0; }
        button { cursor: pointer; }
        .icon-button { position: relative; display: grid; place-items: center; width: 30px; height: 30px; padding: 0; border: 0; border-radius: 7px; color: #f2eadc; background: transparent; font-size: 1.2rem; line-height: 1; }
        .icon-button:hover, .icon-button:focus-visible { background: #87384d; }
        .icon-button[data-tooltip]:hover::after, .icon-button[data-tooltip]:focus-visible::after { position: absolute; top: calc(100% + 6px); right: 0; z-index: 2; padding: 5px 8px; border-radius: 6px; color: #fff; background: var(--burgundy-dark); content: attr(data-tooltip); white-space: nowrap; font-size: .72rem; font-weight: 500; box-shadow: 0 2px 8px #30291b30; }
        .messages { flex: 1; overflow-y: auto; display: flex; flex-direction: column; align-items: flex-start; gap: 10px; padding: 18px 14px; background: #f5f2e8; }
        .message { width: max-content; max-width: 88%; padding: 10px 12px; border-radius: 13px; line-height: 1.45; overflow-wrap: anywhere; white-space: pre-wrap; font-size: .9rem; }
        .message.user { align-self: flex-end; margin-left: auto; color: #fff; background: var(--burgundy); border-bottom-right-radius: 4px; text-align: left; }
        .message.assistant { color: #34312b; background: #e8e4d3; border-bottom-left-radius: 4px; }
        .typing-indicator { display: flex; align-items: center; gap: 4px; padding: 12px; border-radius: 13px 13px 13px 4px; background: #e8e4d3; }
        .typing-indicator span { width: 6px; height: 6px; border-radius: 50%; background: var(--burgundy); animation: typing-dot .8s ease-in-out infinite; }
        .typing-indicator span:nth-child(2) { animation-delay: .12s; }
        .typing-indicator span:nth-child(3) { animation-delay: .24s; }
        .chat.is-thinking .avatar-art { animation: thinking-bob .7s ease-in-out infinite; }
        .chat.is-thinking .status-dot { animation: status-pulse .8s ease-in-out infinite; }
        .chat.is-replying .avatar-art { animation: reply-bounce .45s ease-in-out 3; }
        .chat.is-replying .status-dot { animation: status-pulse .8s ease-in-out 2; }
        @keyframes typing-dot { 0%, 60%, 100% { transform: translateY(0); opacity: .55; } 30% { transform: translateY(-4px); opacity: 1; } }
        @keyframes thinking-bob { 0%, 100% { transform: translateY(0) rotate(0); } 50% { transform: translateY(-5px) rotate(4deg); } }
        @keyframes reply-bounce { 0%, 100% { transform: translateY(0) rotate(0); } 50% { transform: translateY(-7px) rotate(-5deg); } }
        @keyframes status-pulse { 50% { opacity: .4; } }
        .notice { margin: 0; padding: 10px 14px; color: #7a291d; background: #fff0ed; font-size: .82rem; }
        .composer { padding: 12px; background: #fff; border-top: 1px solid var(--khaki-border); }
        .composer form { display: flex; flex-direction: column; gap: 8px; }
        .mode-choice { display: flex; align-items: center; gap: 8px; color: #514d43; font-size: .78rem; }
        .mode-choice select { padding: 4px 8px; border: 1px solid var(--khaki-border); border-radius: 7px; color: #302d27; background: #fff; font: inherit; }
        .composer-row { display: flex; align-items: flex-end; gap: 8px; }
        textarea { flex: 1; min-width: 0; height: 42px; resize: none; overflow-y: hidden; min-height: 42px; max-height: 96px; padding: 11px 12px; border: 1px solid var(--khaki-border); border-radius: 12px; background: #fff; font-size: .88rem; }
        textarea:focus, button:focus-visible { outline: 3px solid #b7ad79; outline-offset: 2px; }
        .send { min-height: 42px; padding: 0 14px; border: 0; border-radius: 11px; color: #fff; background: var(--burgundy); font-size: .84rem; font-weight: 600; }
        .send:hover { background: var(--burgundy-dark); }
        .launcher { position: fixed; right: 24px; bottom: 24px; display: none; padding: 12px 16px; border: 0; border-radius: 24px; color: white; background: var(--burgundy); box-shadow: 0 6px 20px #30291b25; font-weight: 600; }
        .chat.is-hidden { display: none; }
        .launcher.is-visible { display: block; }
        .history-panel { display: none; flex-direction: column; gap: 6px; max-height: 220px; overflow-y: auto; padding: 10px 12px; background: var(--khaki-light); border-bottom: 1px solid var(--khaki-border); }
        .history-panel.is-open { display: flex; }
        .history-panel-title { margin: 0 0 2px; font-size: .75rem; font-weight: 650; color: #514d43; text-transform: uppercase; letter-spacing: .03em; }
        .history-item { display: flex; align-items: center; gap: 6px; }
        .history-switch { flex: 1; min-width: 0; text-align: left; padding: 7px 10px; border: 1px solid var(--khaki-border); border-radius: 8px; background: #fff; color: #302d27; font-size: .82rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .history-switch:hover { background: #faf8f0; }
        .history-item.is-active .history-switch { border-color: var(--burgundy); background: #fdf6f8; color: var(--burgundy-dark); font-weight: 600; }
        .history-delete { width: 26px; height: 26px; padding: 0; border: 0; border-radius: 6px; background: transparent; color: #7a291d; font-size: 1rem; line-height: 1; }
        .history-delete:hover { background: #f3dfd9; }
        .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        @media (max-width: 480px) {
            .chat { right: 0; bottom: 0; width: 100vw; height: min(620px, 88vh); border-radius: 18px 18px 0 0; }
            .launcher { right: 16px; bottom: 16px; }
        }
        @media (prefers-reduced-motion: reduce) {
            .chat.is-thinking .avatar-art, .chat.is-thinking .status-dot,
            .chat.is-replying .avatar-art, .chat.is-replying .status-dot,
            .typing-indicator span { animation: none; }
        }
    </style>
</head>
<body>
<main class="chat<?= $showReplyAnimation ? ' is-replying' : '' ?>" id="chat-window">
    <header class="chat-header">
        <div class="brand">
            <img class="avatar-art" src="assets/chatbot.png" alt="Chatbot">
            <div class="heading">
                <h1>ChatMia</h1>
                <p class="subtitle"><span class="status-dot" aria-hidden="true"></span><span id="chat-status">À votre écoute</span></p>
            </div>
        </div>
        <div class="header-controls">
            <button class="icon-button" id="toggle-history" type="button" aria-label="Historique des conversations" title="Historique" data-tooltip="Historique" aria-expanded="false">☰</button>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= escape_html($_SESSION['csrf_token']) ?>">
                <button class="icon-button" type="submit" name="clear" value="1" aria-label="Nouveau chat" title="Nouveau chat" data-tooltip="Nouveau chat">+</button>
            </form>
            <button class="icon-button" id="minimize-chat" type="button" aria-label="Réduire le chat" title="Réduire le chat">−</button>
        </div>
    </header>

    <aside class="history-panel" id="history-panel" aria-label="Historique des conversations">
        <p class="history-panel-title">Conversations</p>
        <?php foreach ($conversations as $conv): ?>
            <div class="history-item<?= ($conv['id'] ?? '') === $activeConversationId ? ' is-active' : '' ?>">
                <form method="post" style="flex:1;min-width:0;display:flex;margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= escape_html($_SESSION['csrf_token']) ?>">
                    <button class="history-switch" type="submit" name="switch_conversation" value="<?= escape_html((string) ($conv['id'] ?? '')) ?>">
                        <?= escape_html((string) ($conv['title'] ?? 'Nouvelle discussion')) ?>
                    </button>
                </form>
                <form method="post" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= escape_html($_SESSION['csrf_token']) ?>">
                    <button class="history-delete" type="submit" name="delete_conversation" value="<?= escape_html((string) ($conv['id'] ?? '')) ?>" aria-label="Supprimer cette conversation" title="Supprimer">×</button>
                </form>
            </div>
        <?php endforeach; ?>
    </aside>

    <section class="messages" aria-label="Conversation" aria-live="polite">
        <article class="message assistant">Bonjour ! Comment peut-on vous aider ?</article>
        <?php foreach ($history as $message): ?>
            <article class="message <?= $message['role'] === 'user' ? 'user' : 'assistant' ?>"><?= escape_html($message['content']) ?></article>
        <?php endforeach; ?>
    </section>

    <?php if ($error !== ''): ?>
        <p class="notice" role="alert"><?= escape_html($error) ?></p>
    <?php endif; ?>

    <div class="composer">
        <form id="message-form" method="post">
            <input type="hidden" name="csrf_token" value="<?= escape_html($_SESSION['csrf_token']) ?>">
            <label class="mode-choice" for="mode">
                Modèle :
                <select id="mode" name="mode">
                    <option value="api"<?= $selectedMode === 'api' ? ' selected' : '' ?>>API</option>
                    <option value="local"<?= $selectedMode === 'local' ? ' selected' : '' ?>>Modèle local</option>
                </select>
            </label>
            <div class="composer-row">
                <label class="sr-only" for="message">Votre message</label>
                <textarea id="message" name="message" placeholder="Écrivez votre question…" rows="1" required></textarea>
                <button class="send" type="submit">Envoyer</button>
            </div>
        </form>
    </div>
</main>
<button class="launcher" id="open-chat" type="button" aria-expanded="true">Ouvrir le chat</button>
<script>
    const conversation = document.querySelector('.messages');
    conversation.scrollTop = conversation.scrollHeight;
    const messageInput = document.querySelector('#message');
    messageInput.addEventListener('input', () => {
        messageInput.style.height = 'auto';
        messageInput.style.height = Math.min(messageInput.scrollHeight, 96) + 'px';
        messageInput.style.overflowY = messageInput.scrollHeight > 96 ? 'auto' : 'hidden';
    });
    messageInput.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            if (!sendButton.disabled) {
                messageForm.requestSubmit();
            }
        }
    });
    const chatWindow = document.querySelector('#chat-window');
    const chatStatus = document.querySelector('#chat-status');
    const openChat = document.querySelector('#open-chat');
    if (chatWindow.classList.contains('is-replying')) {
        chatStatus.textContent = 'ChatMia vous répond';
        window.setTimeout(() => {
            chatWindow.classList.remove('is-replying');
            chatStatus.textContent = 'À votre écoute';
        }, 1500);
    }

    const messageForm = document.querySelector('#message-form');
    const sendButton = document.querySelector('.send');

    function showNotice(text) {
        let notice = chatWindow.querySelector('.notice');
        if (!notice) {
            notice = document.createElement('p');
            notice.className = 'notice';
            notice.setAttribute('role', 'alert');
            chatWindow.insertBefore(notice, document.querySelector('.composer'));
        }
        notice.textContent = text;
    }

    function clearNotice() {
        const notice = chatWindow.querySelector('.notice');
        if (notice) {
            notice.remove();
        }
    }

    messageForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const text = messageInput.value.trim();
        if (!text) {
            return;
        }

        clearNotice();
        const formData = new FormData(messageForm);
        formData.append('ajax', '1');

        const userBubble = document.createElement('article');
        userBubble.className = 'message user';
        userBubble.textContent = text;
        conversation.appendChild(userBubble);

        messageInput.value = '';
        messageInput.style.height = 'auto';
        messageInput.style.overflowY = 'hidden';

        chatWindow.classList.add('is-thinking');
        chatStatus.textContent = 'ChatMia réfléchit…';

        const typingIndicator = document.createElement('div');
        typingIndicator.className = 'typing-indicator';
        typingIndicator.setAttribute('role', 'status');
        typingIndicator.setAttribute('aria-label', 'ChatMia est en train de répondre');
        typingIndicator.innerHTML = '<span></span><span></span><span></span>';
        conversation.appendChild(typingIndicator);
        conversation.scrollTop = conversation.scrollHeight;
        sendButton.disabled = true;

        try {
            const response = await fetch(window.location.href, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData,
            });
            const rawText = await response.text();
            let data;
            try {
                data = JSON.parse(rawText);
            } catch (parseErr) {
                throw new Error('Réponse invalide du serveur (HTTP ' + response.status + ') : ' + rawText.slice(0, 120));
            }

            typingIndicator.remove();
            chatWindow.classList.remove('is-thinking');

            if (data.ok && data.reply !== null) {
                const assistantBubble = document.createElement('article');
                assistantBubble.className = 'message assistant';
                assistantBubble.textContent = data.reply;
                conversation.appendChild(assistantBubble);
                conversation.scrollTop = conversation.scrollHeight;

                chatWindow.classList.add('is-replying');
                chatStatus.textContent = 'ChatMia vous répond';
                window.setTimeout(() => {
                    chatWindow.classList.remove('is-replying');
                    chatStatus.textContent = 'À votre écoute';
                }, 1500);
            } else {
                chatStatus.textContent = 'À votre écoute';
                showNotice(data.error || 'Une erreur est survenue.');
            }
        } catch (err) {
            typingIndicator.remove();
            chatWindow.classList.remove('is-thinking');
            chatStatus.textContent = 'À votre écoute';
            showNotice(err && err.message ? err.message : 'Impossible de contacter le serveur.');
        } finally {
            sendButton.disabled = false;
            messageInput.focus();
        }
    });
    const historyPanel = document.querySelector('#history-panel');
    const toggleHistory = document.querySelector('#toggle-history');
    toggleHistory.addEventListener('click', () => {
        const isOpen = historyPanel.classList.toggle('is-open');
        toggleHistory.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });

    document.querySelector('#minimize-chat').addEventListener('click', () => {
        chatWindow.classList.add('is-hidden');
        openChat.classList.add('is-visible');
        openChat.setAttribute('aria-expanded', 'false');
    });
    openChat.addEventListener('click', () => {
        chatWindow.classList.remove('is-hidden');
        openChat.classList.remove('is-visible');
        openChat.setAttribute('aria-expanded', 'true');
    });
</script>
</body>
</html>
