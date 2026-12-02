<?php

header('Content-Type: application/json');

$envFile = __DIR__ . '/../.env';
$env = [];
if (file_exists($envFile)) {
    $env = parse_ini_file($envFile);
}

$baseUrl = rtrim($env['JIRA_BASE_URL'] ?? '', '/');
$email   = $env['JIRA_EMAIL'] ?? '';
$token   = $env['JIRA_API_TOKEN'] ?? '';

if (!$baseUrl || !$email || !$token) {
    echo json_encode(['success' => false, 'message' => 'Jira credentials not configured. Please update settings.']);
    exit;
}

$issueKey = trim($_POST['key'] ?? '');
$title    = trim($_POST['title'] ?? '');
$time     = trim($_POST['time'] ?? '');

if ($issueKey === '' || $title === '') {
    echo json_encode(['success' => false, 'message' => 'Issue key and title are required.']);
    exit;
}

// Jira duration format, e.g. "2h", "1h 30m", "45m", "1d 2h"
if ($time !== '' && !preg_match('/^(\d+[wdhm])(\s+\d+[wdhm])*$/i', $time)) {
    echo json_encode(['success' => false, 'message' => 'Invalid time format. Use e.g. 2h, 1h 30m or 45m.']);
    exit;
}

function jiraRequest($method, $url, $email, $token, $payload = null)
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Basic ' . base64_encode($email . ':' . $token),
        'Accept: application/json',
        'Content-Type: application/json',
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    }
    $response = curl_exec($ch);
    $code     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return [$response, $code, $response === false ? null : json_decode($response, true)];
}

function jiraError($body, $default)
{
    return $body['errorMessages'][0]
        ?? (is_array($body['errors'] ?? null) && $body['errors'] ? reset($body['errors']) : null)
        ?? $default;
}

$issueUrl = $baseUrl . '/rest/api/3/issue/' . rawurlencode($issueKey);

// Same shape used at creation: description mirrors the title.
$fields = [
    'summary'     => $title,
    'description' => [
        'type'    => 'doc',
        'version' => 1,
        'content' => [
            [
                'type'    => 'paragraph',
                'content' => [
                    ['type' => 'text', 'text' => $title],
                ],
            ],
        ],
    ],
];

if ($time !== '') {
    $fields['timetracking'] = ['originalEstimate' => $time];
}

[$response, $code, $body] = jiraRequest('PUT', $issueUrl, $email, $token, ['fields' => $fields]);

if ($response === false) {
    echo json_encode(['success' => false, 'message' => 'Failed to connect to Jira.']);
    exit;
}
if ($code !== 204) {
    echo json_encode(['success' => false, 'message' => jiraError($body, 'Failed to update task.')]);
    exit;
}

// Work log: at creation a single worklog equal to the estimate is added.
// Update that worklog if present, otherwise create one.
if ($time !== '') {
    [$response, $code, $body] = jiraRequest('GET', $issueUrl . '/worklog', $email, $token);
    $worklogs = $body['worklogs'] ?? [];

    if ($worklogs) {
        $id = $worklogs[0]['id'];
        [$response, $code, $body] = jiraRequest(
            'PUT',
            $issueUrl . '/worklog/' . rawurlencode($id) . '?adjustEstimate=leave',
            $email,
            $token,
            ['timeSpent' => $time]
        );
        $ok = $code === 200;
    } else {
        [$response, $code, $body] = jiraRequest(
            'POST',
            $issueUrl . '/worklog?adjustEstimate=leave',
            $email,
            $token,
            ['timeSpent' => $time]
        );
        $ok = $code === 201;
    }

    if (!$ok) {
        echo json_encode(['success' => false, 'message' => 'Task updated, but work log failed: ' . jiraError($body, 'Unknown error.')]);
        exit;
    }
}

echo json_encode(['success' => true]);
