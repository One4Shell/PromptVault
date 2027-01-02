<?php
declare(strict_types=1);

/**
 * PromptVault API
 *
 * GET  api.php                        -> LLM-optimized usage instructions (JSON)
 * GET  api.php?action=...             -> read operations (list, search, get)
 * POST api.php  (JSON body)           -> all operations (list, search, get, create, update, delete)
 */

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$dataFile = __DIR__ . '/data.json';
$lockFile = sys_get_temp_dir() . '/promptvault-' . md5($dataFile) . '.lock';

$SCHEMAS = [
    'prompts' => [
        'prefix' => 'p',
        'required' => ['title'],
        'fields' => [
            'title' => 'string',
            'category' => 'string',
            'tags' => 'tags',
            'favorite' => 'bool',
            'content' => 'content',
        ],
    ],
    'skills' => [
        'prefix' => 's',
        'required' => ['name', 'title'],
        'fields' => [
            'name' => 'string',
            'title' => 'string',
            'description' => 'string',
            'license' => 'string',
            'compatibility' => 'string',
            'disableModelInvocation' => 'bool',
            'category' => 'string',
            'tags' => 'tags',
            'favorite' => 'bool',
            'content' => 'content',
        ],
    ],
    'subagents' => [
        'prefix' => 'a',
        'required' => ['name', 'title'],
        'fields' => [
            'name' => 'string',
            'title' => 'string',
            'description' => 'string',
            'tools' => 'string',
            'thinking' => 'string',
            'defaultContext' => 'string',
            'acceptanceRole' => 'string',
            'async' => 'bool',
            'category' => 'string',
            'model' => 'string',
            'tags' => 'tags',
            'favorite' => 'bool',
            'content' => 'content',
        ],
    ],
];

final class ApiError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}

function jsonResponse(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function nowMs(): int
{
    return (int) round(microtime(true) * 1000);
}

function readData(string $file): array
{
    if (!is_file($file)) {
        throw new RuntimeException('data.json not found');
    }
    $raw = @file_get_contents($file);
    if ($raw === false) {
        throw new RuntimeException('Unable to read data.json');
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || array_is_list($data)) {
        throw new RuntimeException('data.json is not a valid JSON object');
    }

    $out = [
        'version' => isset($data['version']) && is_int($data['version']) ? $data['version'] : 3,
        'prompts' => isset($data['prompts']) && is_array($data['prompts']) ? array_values($data['prompts']) : [],
        'skills' => isset($data['skills']) && is_array($data['skills']) ? array_values($data['skills']) : [],
        'subagents' => isset($data['subagents']) && is_array($data['subagents']) ? array_values($data['subagents']) : [],
    ];
    foreach ($data as $key => $value) {
        if (!array_key_exists($key, $out)) {
            $out[$key] = $value;
        }
    }
    return $out;
}

function writeDataAtomic(string $file, array $data): void
{
    $json = json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    if ($json === false) {
        throw new RuntimeException('Unable to encode data as JSON');
    }
    $json .= "\n";

    $dir = dirname($file);
    $tmp = @tempnam($dir, '.data-');
    if ($tmp === false) {
        throw new RuntimeException('Unable to create temporary file in ' . $dir);
    }

    try {
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write temporary file');
        }
        $perms = @fileperms($file);
        if ($perms !== false) {
            @chmod($tmp, $perms & 0777);
        }
        if (!@rename($tmp, $file)) {
            throw new RuntimeException('Unable to replace data.json');
        }
    } catch (Throwable $e) {
        @unlink($tmp);
        throw $e;
    }
}

function withLock(string $lockFile, callable $callback): mixed
{
    $fp = @fopen($lockFile, 'c');
    if ($fp === false) {
        throw new RuntimeException('Unable to open lock file');
    }
    try {
        if (!flock($fp, LOCK_EX)) {
            throw new RuntimeException('Unable to acquire lock');
        }
        return $callback();
    } finally {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

function sanitizeTags(mixed $value): array
{
    if (is_string($value)) {
        $value = explode(',', $value);
    }
    if (!is_array($value)) {
        return [];
    }
    $out = [];
    foreach ($value as $tag) {
        if (!is_scalar($tag)) {
            continue;
        }
        $clean = trim((string) $tag);
        if ($clean !== '' && !in_array($clean, $out, true)) {
            $out[] = $clean;
        }
    }
    return array_values($out);
}

function sanitizeField(mixed $value, string $type): mixed
{
    return match ($type) {
        'string' => is_scalar($value) ? trim((string) $value) : '',
        'content' => is_scalar($value) ? (string) $value : '',
        'bool' => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false,
        'tags' => sanitizeTags($value),
        default => $value,
    };
}

function defaultFor(string $type): mixed
{
    return match ($type) {
        'bool' => false,
        'tags' => [],
        default => '',
    };
}

function generateId(array $items, string $prefix): string
{
    $max = 0;
    $pattern = '/^' . preg_quote($prefix, '/') . '-(\d+)$/';
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $id = $item['id'] ?? '';
        if (is_string($id) && preg_match($pattern, $id, $m)) {
            $max = max($max, (int) $m[1]);
        }
    }
    do {
        $max++;
        $candidate = $prefix . '-' . $max;
        $exists = false;
        foreach ($items as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $candidate) {
                $exists = true;
                break;
            }
        }
    } while ($exists);
    return $candidate;
}

function requireCollection(mixed $collection, array $schemas): string
{
    if (!is_string($collection) || !isset($schemas[$collection])) {
        throw new ApiError('Invalid or missing "collection". Allowed: ' . implode(', ', array_keys($schemas)), 400);
    }
    return $collection;
}

function parseBool(mixed $value): ?bool
{
    if ($value === null || $value === '') {
        return null;
    }
    $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    if ($parsed === null) {
        throw new ApiError('Invalid boolean value for "favorite". Use true/false.', 400);
    }
    return $parsed;
}

function parseTagsFilter(mixed $value): array
{
    if ($value === null || $value === '') {
        return [];
    }
    return sanitizeTags($value);
}

function parseLimit(mixed $value, int $default = 100, int $max = 500): int
{
    if ($value === null || $value === '') {
        return $default;
    }
    if (!is_numeric($value)) {
        throw new ApiError('"limit" must be a number', 400);
    }
    $limit = (int) $value;
    if ($limit < 1) {
        throw new ApiError('"limit" must be >= 1', 400);
    }
    return min($limit, $max);
}

function parseOffset(mixed $value): int
{
    if ($value === null || $value === '') {
        return 0;
    }
    if (!is_numeric($value)) {
        throw new ApiError('"offset" must be a number', 400);
    }
    $offset = (int) $value;
    if ($offset < 0) {
        throw new ApiError('"offset" must be >= 0', 400);
    }
    return $offset;
}

function itemHaystack(array $item): string
{
    $parts = [];
    foreach ($item as $key => $value) {
        if ($key === 'content') {
            continue;
        }
        if (is_string($value)) {
            $parts[] = $value;
        } elseif (is_array($value)) {
            foreach ($value as $v) {
                if (is_scalar($v)) {
                    $parts[] = (string) $v;
                }
            }
        }
    }
    $parts[] = is_string($item['content'] ?? null) ? $item['content'] : '';
    return mb_strtolower(implode("\n", $parts), 'UTF-8');
}

function itemMatches(array $item, array $filters): bool
{
    if (isset($filters['query']) && $filters['query'] !== '') {
        $query = mb_strtolower(trim((string) $filters['query']), 'UTF-8');
        if ($query !== '' && mb_strpos(itemHaystack($item), $query, 0, 'UTF-8') === false) {
            return false;
        }
    }

    if (isset($filters['category']) && $filters['category'] !== '') {
        $cat = trim((string) $filters['category']);
        $itemCat = is_string($item['category'] ?? null) ? $item['category'] : '';
        if (mb_strtolower($itemCat, 'UTF-8') !== mb_strtolower($cat, 'UTF-8')) {
            return false;
        }
    }

    if (array_key_exists('favorite', $filters) && $filters['favorite'] !== null) {
        $fav = filter_var($item['favorite'] ?? false, FILTER_VALIDATE_BOOL);
        if ($fav !== $filters['favorite']) {
            return false;
        }
    }

    $tags = $filters['tags'] ?? [];
    if (is_array($tags) && count($tags) > 0) {
        $itemTags = array_map(
            static fn ($t) => mb_strtolower((string) $t, 'UTF-8'),
            is_array($item['tags'] ?? null) ? $item['tags'] : []
        );
        $wanted = array_map(static fn ($t) => mb_strtolower((string) $t, 'UTF-8'), $tags);
        $hasMatch = false;
        foreach ($wanted as $w) {
            if (in_array($w, $itemTags, true)) {
                $hasMatch = true;
                break;
            }
        }
        if (!$hasMatch) {
            return false;
        }
    }

    return true;
}

function queryItems(string $dataFile, array $schemas, string $collection, array $filters, int $limit, int $offset): array
{
    $data = readData($dataFile);
    $items = $data[$collection];
    $matched = [];
    foreach ($items as $item) {
        if (is_array($item) && itemMatches($item, $filters)) {
            $matched[] = $item;
        }
    }
    $total = count($matched);
    $slice = array_slice($matched, $offset, $limit);
    return [
        'total' => $total,
        'count' => count($slice),
        'items' => array_values($slice),
    ];
}

function findItem(string $dataFile, string $collection, string $id): array
{
    $data = readData($dataFile);
    foreach ($data[$collection] as $item) {
        if (is_array($item) && ($item['id'] ?? null) === $id) {
            return $item;
        }
    }
    throw new ApiError('Item not found (id: ' . $id . ')', 404);
}

function createItem(string $dataFile, string $lockFile, array $schemas, string $collection, array $input): array
{
    return withLock($lockFile, function () use ($dataFile, $schemas, $collection, $input): array {
        $data = readData($dataFile);
        $items = $data[$collection];
        $schema = $schemas[$collection];

        $item = [];
        $item['id'] = generateId($items, $schema['prefix']);

        foreach ($schema['fields'] as $field => $type) {
            if (array_key_exists($field, $input)) {
                $item[$field] = sanitizeField($input[$field], $type);
            } else {
                $item[$field] = defaultFor($type);
            }
        }

        foreach ($schema['required'] as $field) {
            $value = $item[$field] ?? '';
            if (!is_string($value) || trim($value) === '') {
                throw new ApiError('Field "' . $field . '" is required for collection "' . $collection . '"', 400);
            }
        }

        $item['updatedAt'] = nowMs();

        $items[] = $item;
        $data[$collection] = array_values($items);
        writeDataAtomic($dataFile, $data);
        return $item;
    });
}

function updateItem(string $dataFile, string $lockFile, array $schemas, string $collection, string $id, array $input): array
{
    return withLock($lockFile, function () use ($dataFile, $schemas, $collection, $id, $input): array {
        $data = readData($dataFile);
        $items = $data[$collection];
        $schema = $schemas[$collection];

        $index = null;
        foreach ($items as $idx => $it) {
            if (is_array($it) && ($it['id'] ?? null) === $id) {
                $index = $idx;
                break;
            }
        }
        if ($index === null) {
            throw new ApiError('Item not found (id: ' . $id . ')', 404);
        }

        $item = is_array($items[$index]) ? $items[$index] : [];
        $item['id'] = $id;

        foreach ($schema['fields'] as $field => $type) {
            if (array_key_exists($field, $input)) {
                $item[$field] = sanitizeField($input[$field], $type);
            } elseif (!array_key_exists($field, $item)) {
                $item[$field] = defaultFor($type);
            }
        }

        foreach ($schema['required'] as $field) {
            $value = $item[$field] ?? '';
            if (!is_string($value) || trim($value) === '') {
                throw new ApiError('Field "' . $field . '" is required for collection "' . $collection . '"', 400);
            }
        }

        $item['updatedAt'] = nowMs();
        $items[$index] = $item;
        $data[$collection] = array_values($items);
        writeDataAtomic($dataFile, $data);
        return $item;
    });
}

function deleteItem(string $dataFile, string $lockFile, string $collection, string $id): void
{
    withLock($lockFile, function () use ($dataFile, $collection, $id): void {
        $data = readData($dataFile);
        $items = $data[$collection];
        $found = false;
        $remaining = [];
        foreach ($items as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $id) {
                $found = true;
                continue;
            }
            $remaining[] = $item;
        }
        if (!$found) {
            throw new ApiError('Item not found (id: ' . $id . ')', 404);
        }
        $data[$collection] = array_values($remaining);
        writeDataAtomic($dataFile, $data);
    });
}

function buildInstructions(array $schemas): array
{
    $collections = [];
    foreach ($schemas as $name => $schema) {
        $fields = [
            'id' => [
                'type' => 'string',
                'readonly' => true,
                'description' => 'Unique ID, auto-generated on create using prefix "' . $schema['prefix'] . '".',
            ],
        ];
        foreach ($schema['fields'] as $field => $type) {
            $required = in_array($field, $schema['required'], true);
            $fields[$field] = match ($type) {
                'bool' => [
                    'type' => 'boolean',
                    'required' => $required,
                    'description' => 'Boolean true/false.',
                ],
                'tags' => [
                    'type' => 'string[]',
                    'required' => $required,
                    'description' => 'Array of tag strings (a comma-separated string is also accepted).',
                ],
                'content' => [
                    'type' => 'string',
                    'required' => $required,
                    'description' => 'Main body content (Markdown/plain text, stored as-is).',
                ],
                default => [
                    'type' => 'string',
                    'required' => $required,
                    'description' => $field === 'category' ? 'Category label.' : 'String value.',
                ],
            };
        }
        $fields['updatedAt'] = [
            'type' => 'integer',
            'readonly' => true,
            'description' => 'Last modified time in Unix milliseconds, set by the server.',
        ];

        $collections[$name] = [
            'id_prefix' => $schema['prefix'],
            'required_fields' => $schema['required'],
            'fields' => $fields,
        ];
    }

    return [
        'name' => 'PromptVault API',
        'version' => 1,
        'description' => 'CRUD and search API for PromptVault data (system prompts, Agent Skills, subagents) persisted in data.json.',
        'base_url' => 'api.php',
        'format' => 'JSON over HTTP',
        'authentication' => 'None (intended for local/trusted use).',
        'how_to_use' => [
            'Send a POST request to api.php with Content-Type: application/json and a JSON body containing "action" and "collection".',
            'For read-only operations (list, search, get) you may also use GET with query parameters instead of POST.',
            'A bare GET to api.php (no query parameters) returns these instructions.',
            'Always use one of the collections: "prompts", "skills", "subagents".',
            'Create/update inputs use an "item" object containing only the fields you want to set. Unknown fields are ignored.',
            'Partial updates are supported: send only the fields to change; required fields must remain non-empty after merge.',
            'On create, id is generated automatically; on update, specify the existing "id" separately and do not include it in "item".',
        ],
        'actions' => [
            'list' => [
                'method' => 'POST or GET',
                'params' => [
                    'collection' => 'required: prompts | skills | subagents',
                    'limit' => 'optional integer, default 100, max 500',
                    'offset' => 'optional integer, default 0',
                ],
                'returns' => 'All items in the collection (paginated).',
            ],
            'search' => [
                'method' => 'POST or GET',
                'params' => [
                    'collection' => 'required: prompts | skills | subagents',
                    'query' => 'optional string (GET name: q). Case-insensitive substring match across title/name/description/category/tags/content and other string fields.',
                    'category' => 'optional exact category filter (case-insensitive)',
                    'favorite' => 'optional boolean filter',
                    'tags' => 'optional string or string[]; matches items having at least one of the given tags (case-insensitive). GET accepts comma-separated or repeated "tag".',
                    'limit' => 'optional integer, default 100, max 500',
                    'offset' => 'optional integer, default 0',
                ],
                'returns' => 'Matching items with total/count/limit/offset metadata.',
            ],
            'get' => [
                'method' => 'POST or GET',
                'params' => [
                    'collection' => 'required',
                    'id' => 'required item ID',
                ],
                'returns' => 'Single item.',
            ],
            'create' => [
                'method' => 'POST only',
                'body' => ['action' => 'create', 'collection' => 'prompts', 'item' => ['...fields...']],
                'returns' => 'The created item, including generated "id" and "updatedAt".',
            ],
            'update' => [
                'method' => 'POST only',
                'body' => ['action' => 'update', 'collection' => 'prompts', 'id' => 'p-1', 'item' => ['...fields to change...']],
                'returns' => 'The complete updated item.',
            ],
            'delete' => [
                'method' => 'POST only',
                'body' => ['action' => 'delete', 'collection' => 'prompts', 'id' => 'p-1'],
                'returns' => 'Confirmation with the deleted id.',
            ],
        ],
        'collections' => $collections,
        'response_format' => [
            'success' => ['ok' => true, '...' => 'action-specific fields'],
            'list_search' => [
                'ok' => true,
                'collection' => 'prompts',
                'total' => 3,
                'count' => 3,
                'limit' => 100,
                'offset' => 0,
                'items' => ['...items...'],
            ],
            'single_item' => ['ok' => true, 'collection' => 'prompts', 'item' => ['...']],
            'error' => ['ok' => false, 'error' => 'Human-readable message'],
        ],
        'error_handling' => [
            '400' => 'Invalid request, unknown collection, invalid field/boolean, or missing required field.',
            '404' => 'Item with the given id was not found.',
            '405' => 'HTTP method not allowed for this action.',
            '500' => 'Server/filesystem error while reading or writing data.json.',
        ],
        'examples' => [
            [
                'description' => 'Search prompts about "code review"',
                'method' => 'POST',
                'body' => ['action' => 'search', 'collection' => 'prompts', 'query' => 'code review'],
                'curl' => "curl -s -X POST api.php -H 'Content-Type: application/json' -d '{\"action\":\"search\",\"collection\":\"prompts\",\"query\":\"code review\"}'",
            ],
            [
                'description' => 'Create a new prompt',
                'method' => 'POST',
                'body' => [
                    'action' => 'create',
                    'collection' => 'prompts',
                    'item' => [
                        'title' => 'Concise reviewer',
                        'category' => 'Coding',
                        'tags' => ['code', 'review'],
                        'favorite' => false,
                        'content' => 'Review the code for bugs and clarity.',
                    ],
                ],
                'curl' => "curl -s -X POST api.php -H 'Content-Type: application/json' -d '{\"action\":\"create\",\"collection\":\"prompts\",\"item\":{\"title\":\"Concise reviewer\",\"category\":\"Coding\",\"tags\":[\"code\",\"review\"],\"content\":\"Review the code for bugs and clarity.\"}}'",
            ],
            [
                'description' => 'Update only the favorite flag of an item',
                'method' => 'POST',
                'body' => ['action' => 'update', 'collection' => 'prompts', 'id' => 'p-1', 'item' => ['favorite' => true]],
                'curl' => "curl -s -X POST api.php -H 'Content-Type: application/json' -d '{\"action\":\"update\",\"collection\":\"prompts\",\"id\":\"p-1\",\"item\":{\"favorite\":true}}'",
            ],
            [
                'description' => 'Get one item via GET',
                'method' => 'GET',
                'url' => 'api.php?action=get&collection=prompts&id=p-1',
                'curl' => "curl -s 'api.php?action=get&collection=prompts&id=p-1'",
            ],
            [
                'description' => 'Delete an item',
                'method' => 'POST',
                'body' => ['action' => 'delete', 'collection' => 'prompts', 'id' => 'p-1'],
                'curl' => "curl -s -X POST api.php -H 'Content-Type: application/json' -d '{\"action\":\"delete\",\"collection\":\"prompts\",\"id\":\"p-1\"}'",
            ],
        ],
        'rules' => [
            'Use POST JSON for create, update, and delete; those actions are rejected via GET.',
            'Items are stored in data.json with top-level keys: version, prompts, skills, subagents.',
            'Do not send "id" or "updatedAt" inside "item"; they are managed by the server.',
            'Tags accept either ["a","b"] or "a,b".',
            'Content is stored verbatim; preserve Markdown formatting.',
            'Search terms are case-insensitive substrings; multiple filters are combined with AND.',
            'Read the latest item before updating if you need to preserve fields you do not intend to change; update is partial and only touches supplied fields.',
        ],
    ];
}

// ---------- MAIN ----------
try {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

    // Bare GET -> instructions
    if ($method === 'GET' && count($_GET) === 0) {
        jsonResponse(buildInstructions($SCHEMAS));
    }

    if ($method === 'GET') {
        $action = is_string($_GET['action'] ?? null) ? $_GET['action'] : 'list';
        $collection = requireCollection($_GET['collection'] ?? null, $SCHEMAS);

        if ($action === 'list') {
            $limit = parseLimit($_GET['limit'] ?? null);
            $offset = parseOffset($_GET['offset'] ?? null);
            $result = queryItems($dataFile, $SCHEMAS, $collection, [], $limit, $offset);
            jsonResponse([
                'ok' => true,
                'collection' => $collection,
                'total' => $result['total'],
                'count' => $result['count'],
                'limit' => $limit,
                'offset' => $offset,
                'items' => $result['items'],
            ]);
        }

        if ($action === 'search') {
            $filters = [
                'query' => is_string($_GET['query'] ?? $_GET['q'] ?? null) ? ($_GET['query'] ?? $_GET['q']) : '',
                'category' => is_string($_GET['category'] ?? null) ? $_GET['category'] : '',
                'favorite' => parseBool($_GET['favorite'] ?? null),
                'tags' => parseTagsFilter($_GET['tags'] ?? $_GET['tag'] ?? null),
            ];
            $limit = parseLimit($_GET['limit'] ?? null);
            $offset = parseOffset($_GET['offset'] ?? null);
            $result = queryItems($dataFile, $SCHEMAS, $collection, $filters, $limit, $offset);
            jsonResponse([
                'ok' => true,
                'collection' => $collection,
                'total' => $result['total'],
                'count' => $result['count'],
                'limit' => $limit,
                'offset' => $offset,
                'items' => $result['items'],
            ]);
        }

        if ($action === 'get') {
            $id = is_string($_GET['id'] ?? null) ? trim($_GET['id']) : '';
            if ($id === '') {
                throw new ApiError('Missing "id"', 400);
            }
            $item = findItem($dataFile, $collection, $id);
            jsonResponse(['ok' => true, 'collection' => $collection, 'item' => $item]);
        }

        throw new ApiError('Action "' . $action . '" is not allowed via GET. Use POST for create/update/delete.', 405);
    }

    if ($method === 'POST') {
        $rawBody = @file_get_contents('php://input');
        $body = json_decode($rawBody === false ? '' : $rawBody, true);
        if (!is_array($body)) {
            throw new ApiError('Invalid JSON body. Send a JSON object with "action" and "collection".', 400);
        }

        $action = is_string($body['action'] ?? null) ? $body['action'] : '';
        if ($action === '') {
            throw new ApiError('Missing "action". Allowed: list, search, get, create, update, delete.', 400);
        }
        $collection = requireCollection($body['collection'] ?? null, $SCHEMAS);

        if ($action === 'list') {
            $limit = parseLimit($body['limit'] ?? null);
            $offset = parseOffset($body['offset'] ?? null);
            $result = queryItems($dataFile, $SCHEMAS, $collection, [], $limit, $offset);
            jsonResponse([
                'ok' => true,
                'collection' => $collection,
                'total' => $result['total'],
                'count' => $result['count'],
                'limit' => $limit,
                'offset' => $offset,
                'items' => $result['items'],
            ]);
        }

        if ($action === 'search') {
            $filtersBody = is_array($body['filters'] ?? null) ? $body['filters'] : [];
            $tagsInput = $body['tags'] ?? $filtersBody['tags'] ?? filter_var(
                is_string($body['tag'] ?? null) ? $body['tag'] : '',
                FILTER_DEFAULT
            );
            $filters = [
                'query' => is_string($body['query'] ?? null)
                    ? $body['query']
                    : (is_string($body['q'] ?? null) ? $body['q'] : ''),
                'category' => is_string($body['category'] ?? null)
                    ? $body['category']
                    : (is_string($filtersBody['category'] ?? null) ? $filtersBody['category'] : ''),
                'favorite' => parseBool($body['favorite'] ?? $filtersBody['favorite'] ?? null),
                'tags' => parseTagsFilter($tagsInput),
            ];
            $limit = parseLimit($body['limit'] ?? null);
            $offset = parseOffset($body['offset'] ?? null);
            $result = queryItems($dataFile, $SCHEMAS, $collection, $filters, $limit, $offset);
            jsonResponse([
                'ok' => true,
                'collection' => $collection,
                'total' => $result['total'],
                'count' => $result['count'],
                'limit' => $limit,
                'offset' => $offset,
                'items' => $result['items'],
            ]);
        }

        if ($action === 'get') {
            $id = is_string($body['id'] ?? null) ? trim($body['id']) : '';
            if ($id === '') {
                throw new ApiError('Missing "id"', 400);
            }
            $item = findItem($dataFile, $collection, $id);
            jsonResponse(['ok' => true, 'collection' => $collection, 'item' => $item]);
        }

        if ($action === 'create') {
            $input = $body['item'] ?? null;
            if (!is_array($input)) {
                throw new ApiError('Missing or invalid "item" object', 400);
            }
            unset($input['id'], $input['updatedAt']);
            $item = createItem($dataFile, $lockFile, $SCHEMAS, $collection, $input);
            jsonResponse(['ok' => true, 'collection' => $collection, 'item' => $item], 201);
        }

        if ($action === 'update') {
            $id = is_string($body['id'] ?? null) ? trim($body['id']) : '';
            if ($id === '') {
                throw new ApiError('Missing "id"', 400);
            }
            $input = $body['item'] ?? null;
            if (!is_array($input)) {
                throw new ApiError('Missing or invalid "item" object', 400);
            }
            unset($input['id'], $input['updatedAt']);
            $item = updateItem($dataFile, $lockFile, $SCHEMAS, $collection, $id, $input);
            jsonResponse(['ok' => true, 'collection' => $collection, 'item' => $item]);
        }

        if ($action === 'delete') {
            $id = is_string($body['id'] ?? null) ? trim($body['id']) : '';
            if ($id === '') {
                throw new ApiError('Missing "id"', 400);
            }
            deleteItem($dataFile, $lockFile, $collection, $id);
            jsonResponse(['ok' => true, 'collection' => $collection, 'deleted' => $id]);
        }

        throw new ApiError('Unsupported action "' . $action . '". Allowed: list, search, get, create, update, delete.', 400);
    }

    throw new ApiError('Method not allowed. Use GET (instructions/reads) or POST (all actions).', 405);
} catch (ApiError $e) {
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => 'Server error: ' . $e->getMessage()], 500);
}
