<?php
declare(strict_types=1);

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf'];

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
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function nowMs(): int
{
    return (int) round(microtime(true) * 1000);
}

function readData(string $file): array
{
    if (!is_file($file)) {
        throw new RuntimeException('File data.json non trovato');
    }
    $raw = @file_get_contents($file);
    if ($raw === false) {
        throw new RuntimeException('Impossibile leggere data.json');
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || array_is_list($data)) {
        throw new RuntimeException('data.json non è un oggetto JSON valido');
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
        throw new RuntimeException('Impossibile codificare i dati in JSON');
    }
    $json .= "\n";

    $dir = dirname($file);
    $tmp = @tempnam($dir, '.data-');
    if ($tmp === false) {
        throw new RuntimeException('Impossibile creare il file temporaneo in ' . $dir);
    }

    try {
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new RuntimeException('Impossibile scrivere il file temporaneo');
        }
        $perms = @fileperms($file);
        if ($perms !== false) {
            @chmod($tmp, $perms & 0777);
        }
        if (!@rename($tmp, $file)) {
            throw new RuntimeException('Impossibile sostituire data.json');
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
        throw new RuntimeException('Impossibile aprire il file di lock');
    }
    try {
        if (!flock($fp, LOCK_EX)) {
            throw new RuntimeException('Impossibile ottenere il lock');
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

function saveItem(string $dataFile, string $lockFile, array $schemas, string $collection, array $input): array
{
    return withLock($lockFile, function () use ($dataFile, $schemas, $collection, $input): array {
        $data = readData($dataFile);
        $items = $data[$collection];
        $schema = $schemas[$collection];

        $id = isset($input['id']) && is_string($input['id']) ? trim($input['id']) : '';
        $existingIndex = null;
        if ($id !== '') {
            foreach ($items as $idx => $it) {
                if (is_array($it) && ($it['id'] ?? null) === $id) {
                    $existingIndex = $idx;
                    break;
                }
            }
            if ($existingIndex === null) {
                throw new ApiError('Elemento non trovato (id: ' . $id . ')', 404);
            }
        }

        $item = $existingIndex !== null ? $items[$existingIndex] : [];
        if (!is_array($item)) {
            $item = [];
        }
        $item['id'] = $existingIndex !== null ? $id : generateId($items, $schema['prefix']);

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
                throw new ApiError('Il campo "' . $field . '" è obbligatorio');
            }
        }

        $item['updatedAt'] = nowMs();

        if ($existingIndex !== null) {
            $items[$existingIndex] = $item;
        } else {
            $items[] = $item;
        }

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
            throw new ApiError('Elemento non trovato (id: ' . $id . ')', 404);
        }
        $data[$collection] = array_values($remaining);
        writeDataAtomic($dataFile, $data);
    });
}

// ---------- POST API ----------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!is_string($token) || !hash_equals($csrf, $token)) {
            throw new ApiError('Sessione scaduta o token non valido. Ricarica la pagina.', 403);
        }

        $rawBody = @file_get_contents('php://input');
        $body = json_decode($rawBody === false ? '' : $rawBody, true);
        if (!is_array($body)) {
            throw new ApiError('Richiesta JSON non valida');
        }

        $action = $body['action'] ?? '';

        if ($action === 'save') {
            $collection = $body['collection'] ?? '';
            if (!is_string($collection) || !isset($SCHEMAS[$collection])) {
                throw new ApiError('Collezione non valida');
            }
            $input = $body['item'] ?? null;
            if (!is_array($input)) {
                throw new ApiError('Elemento non valido');
            }
            $saved = saveItem($dataFile, $lockFile, $SCHEMAS, $collection, $input);
            jsonResponse(['ok' => true, 'item' => $saved]);
        }

        if ($action === 'delete') {
            $collection = $body['collection'] ?? '';
            if (!is_string($collection) || !isset($SCHEMAS[$collection])) {
                throw new ApiError('Collezione non valida');
            }
            $id = $body['id'] ?? '';
            if (!is_string($id) || $id === '') {
                throw new ApiError('ID mancante');
            }
            deleteItem($dataFile, $lockFile, $collection, $id);
            jsonResponse(['ok' => true]);
        }

        throw new ApiError('Azione non supportata');
    } catch (ApiError $e) {
        jsonResponse(['ok' => false, 'error' => $e->getMessage()], $e->status);
    } catch (Throwable $e) {
        jsonResponse(['ok' => false, 'error' => 'Errore del server: ' . $e->getMessage()], 500);
    }
}

// ---------- GET PAGE ----------
$initialData = [
    'version' => 3,
    'prompts' => [],
    'skills' => [],
    'subagents' => [],
];
$loadError = null;
try {
    $initialData = readData($dataFile);
} catch (Throwable $e) {
    $loadError = $e->getMessage();
}

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>

<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#0A0A0C">
    <meta name="csrf-token" content="<?= $escape($csrf) ?>">
    <title>PromptVault · Editor data.json</title>

    <!-- Google Fonts: Inter & JetBrains Mono -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
    <!-- Google Material Icons -->
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons+Round" rel="stylesheet">

    <!-- React 18 UMD -->
    <script crossorigin src="https://unpkg.com/react@18/umd/react.production.min.js"></script>
    <script crossorigin src="https://unpkg.com/react-dom@18/umd/react-dom.production.min.js"></script>

    <!-- Emotion (peer dependency for MUI v5 UMD) -->
    <script crossorigin src="https://unpkg.com/@emotion/react@11.11.4/dist/emotion-react.umd.min.js"></script>
    <script crossorigin src="https://unpkg.com/@emotion/styled@11.11.5/dist/emotion-styled.umd.min.js"></script>

    <!-- Material UI v5 UMD -->
    <script crossorigin src="https://unpkg.com/@mui/material@5.15.15/umd/material-ui.production.min.js"></script>

    <!-- Babel Standalone for in-browser JSX -->
    <script crossorigin src="https://unpkg.com/@babel/standalone@7.24.4/babel.min.js"></script>

    <style>
        html, body { margin: 0; padding: 0; background-color: #0A0A0C; }
        #boot-fallback {
            display: flex;
            min-height: 100vh;
            align-items: center;
            justify-content: center;
            color: #A1A1AA;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            font-size: 14px;
        }
    </style>
</head>
<body>
<div id="root"><div id="boot-fallback">Caricamento editor…</div></div>
<noscript>Questo editor richiede JavaScript attivo.</noscript>

<script type="application/json" id="initial-data"><?= json_encode($initialData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<script>
window.__PROMPTVAULT_LOAD_ERROR__ = <?= json_encode($loadError, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
</script>
<script type="text/babel">
(function () {
    'use strict';

    const {
        useState,
        useEffect,
        useMemo,
        useRef,
        useCallback
    } = React;

    const {
        ThemeProvider,
        createTheme,
        CssBaseline,
        Box,
        AppBar,
        Toolbar,
        Typography,
        IconButton,
        Button,
        Fab,
        Card,
        CardContent,
        CardActions,
        Chip,
        TextField,
        InputAdornment,
        Dialog,
        DialogTitle,
        DialogContent,
        DialogActions,
        FormControlLabel,
        Switch,
        Autocomplete,
        Snackbar,
        Alert,
        Badge,
        Tabs,
        Tab,
        CircularProgress,
        Paper,
        Tooltip,
        useMediaQuery
    } = MaterialUI;

    const CSRF = document.querySelector('meta[name="csrf-token"]').content;
    const INITIAL = (() => {
        try {
            const parsed = JSON.parse(document.getElementById('initial-data').textContent || '{}');
            return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
        } catch (err) {
            return {};
        }
    })();
    const LOAD_ERROR = typeof window.__PROMPTVAULT_LOAD_ERROR__ === 'string'
        ? window.__PROMPTVAULT_LOAD_ERROR__
        : null;

    const CONFIG = {
        prompts: {
            label: 'Prompt',
            singular: 'prompt',
            titleField: 'title',
            preview: (item) => item.content || '',
            fields: [
                { key: 'title', label: 'Titolo', type: 'text', required: true, placeholder: 'Titolo del prompt' },
                { key: 'favorite', label: 'Preferito', type: 'bool' },
                { key: 'category', label: 'Categoria', type: 'text', list: 'categories' },
                { key: 'tags', label: 'Tag', type: 'tags', placeholder: 'Coding, Agent, …' },
                { key: 'content', label: 'Contenuto', type: 'textarea', rows: 14, placeholder: 'Contenuto del prompt…' }
            ]
        },
        skills: {
            label: 'Skill',
            singular: 'skill',
            titleField: 'title',
            preview: (item) => item.description || item.content || '',
            fields: [
                { key: 'name', label: 'Nome (slug)', type: 'text', required: true, placeholder: 'es. docx' },
                { key: 'title', label: 'Titolo', type: 'text', required: true, placeholder: 'Titolo della skill' },
                { key: 'favorite', label: 'Preferito', type: 'bool' },
                { key: 'description', label: 'Descrizione', type: 'textarea', rows: 3, placeholder: 'Breve descrizione' },
                { key: 'category', label: 'Categoria', type: 'text', list: 'categories' },
                { key: 'tags', label: 'Tag', type: 'tags', placeholder: 'Documents, DOCX, …' },
                { key: 'license', label: 'Licenza', type: 'text', list: 'licenses' },
                { key: 'compatibility', label: 'Compatibilità', type: 'text', list: 'compatibilities' },
                { key: 'disableModelInvocation', label: 'Disabilita invocazione modello', type: 'bool' },
                { key: 'content', label: 'Contenuto (SKILL.md)', type: 'textarea', rows: 14, placeholder: 'Contenuto della skill…' }
            ]
        },
        subagents: {
            label: 'Subagent',
            singular: 'subagent',
            titleField: 'title',
            preview: (item) => item.description || item.content || '',
            fields: [
                { key: 'name', label: 'Nome (slug)', type: 'text', required: true, placeholder: 'es. code-reviewer' },
                { key: 'title', label: 'Titolo', type: 'text', required: true, placeholder: 'Titolo del subagent' },
                { key: 'favorite', label: 'Preferito', type: 'bool' },
                { key: 'description', label: 'Descrizione', type: 'textarea', rows: 3, placeholder: 'Breve descrizione' },
                { key: 'category', label: 'Categoria', type: 'text', list: 'categories' },
                { key: 'tags', label: 'Tag', type: 'tags', placeholder: 'Review, Quality, …' },
                { key: 'model', label: 'Modello', type: 'text', list: 'models' },
                { key: 'thinking', label: 'Thinking', type: 'text', list: 'thinkings' },
                { key: 'defaultContext', label: 'Default context', type: 'text', list: 'contexts' },
                { key: 'acceptanceRole', label: 'Acceptance role', type: 'text', list: 'roles' },
                { key: 'tools', label: 'Tools', type: 'text', placeholder: 'read, grep, find, ls, bash' },
                { key: 'async', label: 'Async', type: 'bool' },
                { key: 'content', label: 'Istruzioni (contenuto)', type: 'textarea', rows: 14, placeholder: 'Istruzioni del subagent…' }
            ]
        }
    };

    const COLLECTIONS = Object.keys(CONFIG);

    const promptVaultTheme = createTheme({
        palette: {
            mode: 'dark',
            background: {
                default: '#0A0A0C',
                paper: '#131316'
            },
            primary: {
                main: '#818CF8',
                light: '#A5B4FC',
                dark: '#6366F1',
                contrastText: '#0A0A0C'
            },
            secondary: {
                main: '#A1A1AA'
            },
            text: {
                primary: '#F4F4F5',
                secondary: '#A1A1AA'
            },
            divider: 'rgba(255, 255, 255, 0.08)',
            success: {
                main: '#34D399'
            },
            error: {
                main: '#F87171'
            }
        },
        shape: {
            borderRadius: 12
        },
        typography: {
            fontFamily: "'Inter', -apple-system, BlinkMacSystemFont, sans-serif",
            button: {
                textTransform: 'none',
                fontWeight: 500
            },
            h6: {
                fontWeight: 600,
                letterSpacing: '-0.02em'
            }
        },
        components: {
            MuiCssBaseline: {
                styleOverrides: {
                    body: {
                        backgroundColor: '#0A0A0C',
                        color: '#F4F4F5'
                    }
                }
            },
            MuiPaper: {
                defaultProps: {
                    elevation: 0
                },
                styleOverrides: {
                    root: {
                        backgroundImage: 'none',
                        border: '1px solid rgba(255, 255, 255, 0.08)'
                    }
                }
            },
            MuiCard: {
                defaultProps: {
                    elevation: 0
                },
                styleOverrides: {
                    root: {
                        backgroundColor: '#131316',
                        border: '1px solid rgba(255, 255, 255, 0.08)',
                        borderRadius: 12,
                        transition: 'border-color 180ms ease, background-color 180ms ease, transform 180ms ease',
                        '&:hover': {
                            borderColor: 'rgba(129, 140, 248, 0.35)',
                            backgroundColor: '#16161A'
                        }
                    }
                }
            },
            MuiButton: {
                styleOverrides: {
                    root: {
                        borderRadius: 10,
                        boxShadow: 'none',
                        '&:hover': {
                            boxShadow: 'none'
                        }
                    },
                    containedPrimary: {
                        backgroundColor: '#818CF8',
                        color: '#0A0A0C',
                        fontWeight: 600,
                        '&:hover': {
                            backgroundColor: '#98A2FA'
                        }
                    }
                }
            },
            MuiOutlinedInput: {
                styleOverrides: {
                    root: {
                        borderRadius: 12,
                        backgroundColor: '#0F0F12',
                        '& fieldset': {
                            borderColor: 'rgba(255, 255, 255, 0.08)'
                        },
                        '&:hover fieldset': {
                            borderColor: 'rgba(255, 255, 255, 0.18)'
                        },
                        '&.Mui-focused fieldset': {
                            borderColor: '#818CF8',
                            borderWidth: '1px'
                        }
                    }
                }
            },
            MuiChip: {
                styleOverrides: {
                    root: {
                        borderRadius: 8,
                        fontWeight: 500,
                        fontSize: '0.75rem'
                    }
                }
            },
            MuiDialog: {
                styleOverrides: {
                    paper: {
                        backgroundColor: '#131316',
                        border: '1px solid rgba(255, 255, 255, 0.1)',
                        backgroundImage: 'none'
                    }
                }
            }
        }
    });

    const MatIcon = ({ name, sx = {} }) => (
        <span className="material-icons-round" style={{ display: 'inline-flex', alignItems: 'center', ...sx }}>
            {name}
        </span>
    );

    function emptyForm(collection, item) {
        const cfg = CONFIG[collection];
        const source = item || {};
        const form = {};
        for (const field of cfg.fields) {
            if (field.type === 'bool') {
                form[field.key] = Boolean(source[field.key]);
            } else if (field.type === 'tags') {
                if (Array.isArray(source[field.key])) {
                    form[field.key] = source[field.key].map((tag) => String(tag));
                } else if (typeof source[field.key] === 'string' && source[field.key].trim() !== '') {
                    form[field.key] = source[field.key].split(',').map((tag) => tag.trim()).filter(Boolean);
                } else {
                    form[field.key] = [];
                }
            } else {
                const value = source[field.key];
                form[field.key] = value === null || value === undefined ? '' : String(value);
            }
        }
        return form;
    }

    function App() {
        const theme = promptVaultTheme;
        const isMobile = useMediaQuery(theme.breakpoints.down('sm'));

        const [data, setData] = useState(() => {
            const initial = {};
            for (const key of COLLECTIONS) {
                initial[key] = Array.isArray(INITIAL[key]) ? INITIAL[key].slice() : [];
            }
            return initial;
        });
        const [collection, setCollection] = useState('prompts');
        const [query, setQuery] = useState('');

        const [editing, setEditing] = useState(null);
        const [form, setForm] = useState({});
        const [baseline, setBaseline] = useState('');
        const [errors, setErrors] = useState({});
        const [saving, setSaving] = useState(false);
        const [confirmClose, setConfirmClose] = useState(false);

        const [deleteTarget, setDeleteTarget] = useState(null);
        const [deleting, setDeleting] = useState(false);

        const [favoriteBusy, setFavoriteBusy] = useState({});

        const [snackbar, setSnackbar] = useState({ open: false, message: '', severity: 'info' });

        const searchRef = useRef(null);
        const saveRef = useRef(null);

        const notify = useCallback((message, severity = 'info') => {
            setSnackbar({ open: true, message: message, severity: severity });
        }, []);

        const api = useCallback(async (payload) => {
            const res = await fetch(window.location.pathname, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': CSRF
                },
                body: JSON.stringify(payload)
            });
            let body;
            try {
                body = await res.json();
            } catch (err) {
                throw new Error('Risposta non valida dal server');
            }
            if (!res.ok || !body || body.ok !== true) {
                throw new Error((body && body.error) || ('Errore HTTP ' + res.status));
            }
            return body;
        }, []);

        const options = useMemo(() => {
            const sets = {
                categories: new Set(['Coding', 'Writing', 'System', 'Marketing', 'UI/UX']),
                licenses: new Set(['Universal', 'MIT']),
                compatibilities: new Set(['Universal', 'Coding agents']),
                models: new Set(['Inherit']),
                thinkings: new Set(['low', 'medium', 'high']),
                contexts: new Set(['fresh', 'fork']),
                roles: new Set(['read-only', 'workspace-write'])
            };
            for (const key of COLLECTIONS) {
                for (const item of data[key] || []) {
                    if (item && item.category) sets.categories.add(String(item.category));
                }
            }
            for (const item of data.skills || []) {
                if (item && item.license) sets.licenses.add(String(item.license));
                if (item && item.compatibility) sets.compatibilities.add(String(item.compatibility));
            }
            for (const item of data.subagents || []) {
                if (item && item.model) sets.models.add(String(item.model));
                if (item && item.thinking) sets.thinkings.add(String(item.thinking));
                if (item && item.defaultContext) sets.contexts.add(String(item.defaultContext));
                if (item && item.acceptanceRole) sets.roles.add(String(item.acceptanceRole));
            }
            const out = {};
            for (const [id, values] of Object.entries(sets)) {
                out[id] = Array.from(values).sort();
            }
            return out;
        }, [data]);

        const filteredItems = useMemo(() => {
            const q = query.trim().toLowerCase();
            const list = data[collection] || [];
            if (!q) return list;
            return list.filter((item) => {
                if (!item) return false;
                const parts = [
                    item.title,
                    item.name,
                    item.description,
                    item.category,
                    item.content,
                    Array.isArray(item.tags) ? item.tags.join(' ') : ''
                ];
                return parts.join(' ').toLowerCase().includes(q);
            });
        }, [data, collection, query]);

        const dirty = Boolean(editing) && JSON.stringify(form) !== baseline;

        const openEditor = useCallback((col, item) => {
            const initialForm = emptyForm(col, item);
            setEditing({ collection: col, item: item || null, isNew: !item });
            setForm(initialForm);
            setBaseline(JSON.stringify(initialForm));
            setErrors({});
            setConfirmClose(false);
        }, []);

        const closeEditorNow = useCallback(() => {
            setEditing(null);
            setForm({});
            setBaseline('');
            setErrors({});
            setConfirmClose(false);
        }, []);

        const requestClose = useCallback(() => {
            if (!editing || saving) return;
            if (dirty) {
                setConfirmClose(true);
                return;
            }
            closeEditorNow();
        }, [editing, saving, dirty, closeEditorNow]);

        const updateField = useCallback((key, value) => {
            setForm((prev) => Object.assign({}, prev, { [key]: value }));
            setErrors((prev) => {
                if (!prev[key]) return prev;
                const next = Object.assign({}, prev);
                delete next[key];
                return next;
            });
        }, []);

        const collectForm = useCallback(() => {
            if (!editing) return {};
            const cfg = CONFIG[editing.collection];
            const item = {};
            if (!editing.isNew && editing.item) {
                item.id = editing.item.id;
            }
            for (const field of cfg.fields) {
                const value = form[field.key];
                if (field.type === 'bool') {
                    item[field.key] = Boolean(value);
                } else if (field.type === 'tags') {
                    item[field.key] = Array.isArray(value)
                        ? value.map((tag) => String(tag).trim()).filter(Boolean)
                        : [];
                } else {
                    item[field.key] = value === null || value === undefined ? '' : String(value);
                }
            }
            return item;
        }, [editing, form]);

        const saveEditor = useCallback(async () => {
            if (!editing || saving) return;
            const col = editing.collection;
            const cfg = CONFIG[col];
            const item = collectForm();

            const nextErrors = {};
            let firstInvalid = null;
            for (const field of cfg.fields) {
                if (!field.required) continue;
                const value = item[field.key];
                if (typeof value !== 'string' || value.trim() === '') {
                    nextErrors[field.key] = 'Il campo "' + field.label + '" è obbligatorio';
                    if (!firstInvalid) firstInvalid = field;
                }
            }
            if (firstInvalid) {
                setErrors(nextErrors);
                notify(nextErrors[firstInvalid.key], 'error');
                window.setTimeout(() => {
                    const el = document.getElementById('field-' + firstInvalid.key);
                    if (el && typeof el.focus === 'function') el.focus();
                }, 0);
                return;
            }

            const isNew = editing.isNew;
            setErrors({});
            setSaving(true);
            try {
                const res = await api({ action: 'save', collection: col, item: item });
                const saved = res.item;
                setData((prev) => {
                    const arr = (prev[col] || []).slice();
                    const idx = arr.findIndex((x) => x && x.id === saved.id);
                    if (idx >= 0) arr[idx] = saved;
                    else arr.push(saved);
                    return Object.assign({}, prev, { [col]: arr });
                });
                setSaving(false);
                closeEditorNow();
                notify(isNew ? 'Elemento creato' : 'Modifiche salvate', 'success');
            } catch (err) {
                setSaving(false);
                notify(err && err.message ? err.message : 'Errore durante il salvataggio', 'error');
            }
        }, [editing, saving, collectForm, api, closeEditorNow, notify]);

        saveRef.current = saveEditor;

        const toggleFavorite = useCallback(async (col, item) => {
            const key = col + ':' + item.id;
            if (favoriteBusy[key]) return;
            setFavoriteBusy((prev) => Object.assign({}, prev, { [key]: true }));
            const updated = Object.assign({}, item, { favorite: !item.favorite });
            try {
                const res = await api({ action: 'save', collection: col, item: updated });
                setData((prev) => {
                    const arr = (prev[col] || []).slice();
                    const idx = arr.findIndex((x) => x && x.id === res.item.id);
                    if (idx >= 0) arr[idx] = res.item;
                    return Object.assign({}, prev, { [col]: arr });
                });
                notify(res.item.favorite ? 'Aggiunto ai preferiti' : 'Rimosso dai preferiti', 'info');
            } catch (err) {
                notify(err && err.message ? err.message : "Errore durante l'aggiornamento", 'error');
            } finally {
                setFavoriteBusy((prev) => {
                    const next = Object.assign({}, prev);
                    delete next[key];
                    return next;
                });
            }
        }, [favoriteBusy, api, notify]);

        const confirmDelete = useCallback(async () => {
            if (!deleteTarget || deleting) return;
            const col = deleteTarget.collection;
            const item = deleteTarget.item;
            setDeleting(true);
            try {
                await api({ action: 'delete', collection: col, id: item.id });
                setData((prev) => {
                    const arr = (prev[col] || []).filter((x) => !x || x.id !== item.id);
                    return Object.assign({}, prev, { [col]: arr });
                });
                setDeleteTarget(null);
                setDeleting(false);
                if (editing && !editing.isNew && editing.item && editing.item.id === item.id) {
                    closeEditorNow();
                }
                notify('Elemento eliminato', 'success');
            } catch (err) {
                setDeleting(false);
                notify(err && err.message ? err.message : "Errore durante l'eliminazione", 'error');
            }
        }, [deleteTarget, deleting, api, editing, closeEditorNow, notify]);

        useEffect(() => {
            const handler = (e) => {
                if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                    e.preventDefault();
                    if (searchRef.current) searchRef.current.focus();
                }
                if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's' && editing) {
                    e.preventDefault();
                    if (saveRef.current) saveRef.current();
                }
            };
            document.addEventListener('keydown', handler);
            return () => document.removeEventListener('keydown', handler);
        }, [editing]);

        useEffect(() => {
            const handler = (e) => {
                if (editing && dirty) {
                    e.preventDefault();
                    e.returnValue = '';
                }
            };
            window.addEventListener('beforeunload', handler);
            return () => window.removeEventListener('beforeunload', handler);
        }, [editing, dirty]);

        const activeCfg = CONFIG[collection];
        const activeCount = (data[collection] || []).length;

        const renderField = (field) => {
            const value = form[field.key];
            const err = errors[field.key];

            if (field.type === 'bool') {
                return (
                    <Box key={field.key} sx={{ px: 1.5, py: 1, border: '1px solid rgba(255,255,255,0.08)', borderRadius: 2, bgcolor: '#0F0F12' }}>
                        <FormControlLabel
                            control={
                                <Switch
                                    checked={Boolean(value)}
                                    onChange={(e) => updateField(field.key, e.target.checked)}
                                />
                            }
                            label={field.label}
                            sx={{ m: 0, width: '100%', justifyContent: 'space-between', flexDirection: 'row-reverse' }}
                        />
                    </Box>
                );
            }

            if (field.type === 'tags') {
                const tags = Array.isArray(value) ? value : [];
                return (
                    <Autocomplete
                        key={field.key}
                        multiple
                        freeSolo
                        options={[]}
                        value={tags}
                        onChange={(e, newValue) => {
                            const next = (newValue || [])
                                .map((v) => typeof v === 'string' ? v : (v && (v.inputValue || v.title || v.name)) || '')
                                .map((v) => v.trim())
                                .filter(Boolean);
                            updateField(field.key, next);
                        }}
                        renderInput={(params) => (
                            <TextField
                                {...params}
                                id={'field-' + field.key}
                                label={field.label}
                                placeholder={field.placeholder || 'tag1, tag2'}
                                error={Boolean(err)}
                                helperText={err || 'Premi Invio per aggiungere un tag'}
                            />
                        )}
                    />
                );
            }

            if (field.type === 'textarea') {
                return (
                    <TextField
                        key={field.key}
                        id={'field-' + field.key}
                        label={field.label}
                        required={Boolean(field.required)}
                        placeholder={field.placeholder || ''}
                        multiline
                        rows={field.rows || 14}
                        value={value === null || value === undefined ? '' : String(value)}
                        onChange={(e) => updateField(field.key, e.target.value)}
                        error={Boolean(err)}
                        helperText={err || ' '}
                        InputProps={{
                            sx: field.key === 'content'
                                ? { fontFamily: "'JetBrains Mono', monospace", fontSize: '0.85rem', lineHeight: 1.6 }
                                : undefined
                        }}
                    />
                );
            }

            if (field.list) {
                return (
                    <Autocomplete
                        key={field.key}
                        freeSolo
                        options={options[field.list] || []}
                        value={value === null || value === undefined ? '' : String(value)}
                        inputValue={value === null || value === undefined ? '' : String(value)}
                        onInputChange={(e, newInputValue, reason) => {
                            if (reason === 'input' || reason === 'clear') {
                                updateField(field.key, newInputValue);
                            }
                        }}
                        onChange={(e, newValue) => updateField(field.key, newValue === null || newValue === undefined ? '' : String(newValue))}
                        renderInput={(params) => (
                            <TextField
                                {...params}
                                id={'field-' + field.key}
                                label={field.label}
                                required={Boolean(field.required)}
                                placeholder={field.placeholder || ''}
                                error={Boolean(err)}
                                helperText={err || ' '}
                            />
                        )}
                    />
                );
            }

            return (
                <TextField
                    key={field.key}
                    id={'field-' + field.key}
                    label={field.label}
                    required={Boolean(field.required)}
                    placeholder={field.placeholder || ''}
                    value={value === null || value === undefined ? '' : String(value)}
                    onChange={(e) => updateField(field.key, e.target.value)}
                    error={Boolean(err)}
                    helperText={err || ' '}
                    autoComplete="off"
                    inputProps={{ autoCapitalize: 'off' }}
                />
            );
        };

        const deleteTitle = deleteTarget
            ? (deleteTarget.item.title || deleteTarget.item.name || deleteTarget.item.id || '')
            : '';

        return (
            <ThemeProvider theme={theme}>
                <CssBaseline />
                <AppBar position="sticky" elevation={0} sx={{ bgcolor: 'rgba(10,10,12,0.86)', backdropFilter: 'blur(12px)', borderBottom: '1px solid rgba(255,255,255,0.08)' }}>
                    <Toolbar sx={{ gap: 1.5, maxWidth: 960, width: '100%', mx: 'auto', px: { xs: 2, sm: 3 } }}>
                        <Box sx={{
                            width: 36, height: 36, borderRadius: '11px', flexShrink: 0,
                            display: 'grid', placeItems: 'center',
                            background: 'linear-gradient(135deg, #818CF8, #38BDF8)',
                            color: '#0A0A0C', fontWeight: 800, fontSize: 13
                        }}>PV</Box>
                        <Box sx={{ minWidth: 0, flex: 1 }}>
                            <Typography variant="h6" sx={{ fontSize: 16, lineHeight: 1.2 }}>PromptVault</Typography>
                            <Typography variant="caption" color="text.secondary">Editor data.json</Typography>
                        </Box>
                        <Chip label="Salvataggio diretto" size="small" variant="outlined" sx={{ borderColor: 'rgba(255,255,255,0.12)', color: 'text.secondary' }} />
                    </Toolbar>
                </AppBar>

                <Box component="main" sx={{ maxWidth: 960, width: '100%', mx: 'auto', px: { xs: 2, sm: 3 }, pb: 14 }}>
                    {LOAD_ERROR && (
                        <Alert severity="error" variant="outlined" sx={{ mt: 2, borderRadius: 2 }}>
                            Impossibile leggere data.json: {LOAD_ERROR}
                        </Alert>
                    )}

                    <Tabs
                        value={collection}
                        onChange={(e, value) => {
                            if (typeof value !== 'string' || value === collection) return;
                            setCollection(value);
                            setQuery('');
                        }}
                        variant="scrollable"
                        scrollButtons="auto"
                        aria-label="Collezioni"
                        sx={{ mt: 2, borderBottom: '1px solid rgba(255,255,255,0.08)' }}
                    >
                        {COLLECTIONS.map((key) => (
                            <Tab
                                key={key}
                                value={key}
                                label={
                                    <Badge badgeContent={(data[key] || []).length} color="primary" sx={{ pr: 1.5 }}>
                                        <Box component="span" sx={{ fontWeight: 600 }}>{CONFIG[key].label}</Box>
                                    </Badge>
                                }
                                sx={{ minHeight: 48 }}
                            />
                        ))}
                    </Tabs>

                    <TextField
                        inputRef={searchRef}
                        id="search"
                        type="search"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder="Cerca per titolo, tag, categoria…"
                        aria-label="Cerca"
                        fullWidth
                        sx={{ mt: 2 }}
                        InputProps={{
                            startAdornment: (
                                <InputAdornment position="start">
                                    <MatIcon name="search" sx={{ color: 'text.secondary' }} />
                                </InputAdornment>
                            ),
                            endAdornment: query ? (
                                <InputAdornment position="end">
                                    <Tooltip title="Cancella ricerca">
                                        <IconButton aria-label="Cancella ricerca" size="small" onClick={() => setQuery('')}>
                                            <MatIcon name="close" sx={{ fontSize: 18 }} />
                                        </IconButton>
                                    </Tooltip>
                                </InputAdornment>
                            ) : (
                                <InputAdornment position="end">
                                    <Typography variant="caption" color="text.secondary" sx={{ whiteSpace: 'nowrap' }}>Ctrl/Cmd + K</Typography>
                                </InputAdornment>
                            )
                        }}
                    />

                    {filteredItems.length === 0 ? (
                        <Paper sx={{ mt: 2, py: 6, px: 2, textAlign: 'center', borderStyle: 'dashed' }}>
                            <Typography variant="subtitle1" sx={{ fontWeight: 600 }}>
                                {query.trim() ? 'Nessun risultato' : 'Nessun elemento'}
                            </Typography>
                            <Typography variant="body2" color="text.secondary" sx={{ mt: 0.5 }}>
                                {query.trim()
                                    ? 'Prova a modificare la ricerca.'
                                    : ('Aggiungi il primo ' + activeCfg.singular + ' con il pulsante +.')}
                            </Typography>
                        </Paper>
                    ) : (
                        <Box sx={{
                            mt: 2,
                            display: 'grid',
                            gap: 1.5,
                            gridTemplateColumns: { xs: '1fr', md: 'repeat(2, minmax(0, 1fr))' }
                        }}>
                            {filteredItems.map((item) => {
                                const title = item.title || item.name || item.id || '(senza titolo)';
                                const subtitle = [item.category, item.id].filter(Boolean).join(' · ');
                                const previewRaw = String(activeCfg.preview(item) || '').replace(/\s+/g, ' ').trim();
                                const preview = previewRaw.length > 160 ? previewRaw.slice(0, 157) + '…' : previewRaw;
                                const tags = Array.isArray(item.tags) ? item.tags : [];
                                const favKey = collection + ':' + item.id;
                                const favBusy = Boolean(favoriteBusy[favKey]);

                                return (
                                    <Card
                                        key={item.id}
                                        role="button"
                                        tabIndex={0}
                                        onClick={() => openEditor(collection, item)}
                                        onKeyDown={(e) => {
                                            if (e.key === 'Enter' || e.key === ' ') {
                                                e.preventDefault();
                                                openEditor(collection, item);
                                            }
                                        }}
                                        sx={{
                                            cursor: 'pointer',
                                            display: 'flex',
                                            flexDirection: 'column',
                                            ...(item.favorite ? { borderColor: 'rgba(250, 204, 21, 0.35)' } : {})
                                        }}
                                    >
                                        <CardContent sx={{ flex: 1, pb: 1 }}>
                                            <Box sx={{ display: 'flex', alignItems: 'flex-start', gap: 1 }}>
                                                <Box sx={{ minWidth: 0, flex: 1 }}>
                                                    <Typography variant="subtitle1" sx={{ fontWeight: 600, lineHeight: 1.3, overflowWrap: 'anywhere' }}>
                                                        {title}
                                                    </Typography>
                                                    {subtitle && (
                                                        <Typography variant="caption" color="text.secondary" sx={{ overflowWrap: 'anywhere' }}>
                                                            {subtitle}
                                                        </Typography>
                                                    )}
                                                </Box>
                                                <Tooltip title={item.favorite ? 'Rimuovi dai preferiti' : 'Aggiungi ai preferiti'}>
                                                    <span>
                                                        <IconButton
                                                            aria-label={item.favorite ? 'Rimuovi dai preferiti' : 'Aggiungi ai preferiti'}
                                                            disabled={favBusy}
                                                            onClick={(e) => {
                                                                e.stopPropagation();
                                                                toggleFavorite(collection, item);
                                                            }}
                                                            sx={{ color: item.favorite ? '#FACC15' : 'text.secondary' }}
                                                        >
                                                            {favBusy ? (
                                                                <CircularProgress size={18} />
                                                            ) : (
                                                                <MatIcon name={item.favorite ? 'star' : 'star_outline'} />
                                                            )}
                                                        </IconButton>
                                                    </span>
                                                </Tooltip>
                                            </Box>

                                            {preview && (
                                                <Typography
                                                    variant="body2"
                                                    color="text.secondary"
                                                    sx={{
                                                        mt: 1,
                                                        overflowWrap: 'anywhere',
                                                        display: '-webkit-box',
                                                        WebkitLineClamp: 3,
                                                        WebkitBoxOrient: 'vertical',
                                                        overflow: 'hidden'
                                                    }}
                                                >
                                                    {preview}
                                                </Typography>
                                            )}

                                            {tags.length > 0 && (
                                                <Box sx={{ display: 'flex', flexWrap: 'wrap', gap: 0.75, mt: 1.25 }}>
                                                    {tags.map((tag, idx) => (
                                                        <Chip key={String(tag) + idx} label={String(tag)} size="small" />
                                                    ))}
                                                </Box>
                                            )}
                                        </CardContent>
                                        <CardActions sx={{ px: 2, pb: 1.5, pt: 0, gap: 1 }}>
                                            <Button
                                                size="small"
                                                variant="outlined"
                                                onClick={(e) => {
                                                    e.stopPropagation();
                                                    openEditor(collection, item);
                                                }}
                                            >
                                                Modifica
                                            </Button>
                                            <Button
                                                size="small"
                                                variant="outlined"
                                                color="error"
                                                onClick={(e) => {
                                                    e.stopPropagation();
                                                    setDeleteTarget({ collection, item });
                                                }}
                                            >
                                                Elimina
                                            </Button>
                                        </CardActions>
                                    </Card>
                                );
                            })}
                        </Box>
                    )}
                </Box>

                <Fab
                    color="primary"
                    aria-label="Aggiungi elemento"
                    onClick={() => openEditor(collection, null)}
                    sx={{ position: 'fixed', right: 16, bottom: 18, borderRadius: '18px', boxShadow: '0 12px 30px rgba(99,102,241,0.4)' }}
                >
                    <MatIcon name="add" />
                </Fab>

                <Dialog
                    open={Boolean(editing)}
                    onClose={requestClose}
                    fullScreen={isMobile}
                    fullWidth
                    maxWidth="md"
                    aria-labelledby="editor-dialog-title"
                >
                    {editing && (
                        <>
                            <DialogTitle id="editor-dialog-title" sx={{ display: 'flex', alignItems: 'center', gap: 1, flexWrap: 'wrap', borderBottom: '1px solid rgba(255,255,255,0.08)' }}>
                                <Box component="span" sx={{ flex: 1 }}>
                                    {editing.isNew ? ('Nuovo ' + CONFIG[editing.collection].singular) : ('Modifica ' + CONFIG[editing.collection].singular)}
                                </Box>
                                {!editing.isNew && editing.item && editing.item.id && (
                                    <Chip label={editing.item.id} size="small" variant="outlined" />
                                )}
                            </DialogTitle>
                            <DialogContent sx={{ pt: 2 }}>
                                <Box sx={{ display: 'flex', flexDirection: 'column', gap: 1.5, pt: 0.5 }}>
                                    {CONFIG[editing.collection].fields.map((field) => renderField(field))}
                                </Box>
                            </DialogContent>
                            <DialogActions sx={{ px: 3, py: 2, borderTop: '1px solid rgba(255,255,255,0.08)' }}>
                                <Button onClick={requestClose} disabled={saving} color="inherit">Annulla</Button>
                                <Button
                                    variant="contained"
                                    onClick={saveEditor}
                                    disabled={saving}
                                    startIcon={saving ? <CircularProgress size={16} color="inherit" /> : null}
                                >
                                    {saving ? 'Salvo…' : 'Salva'}
                                </Button>
                            </DialogActions>
                        </>
                    )}
                </Dialog>

                <Dialog
                    open={confirmClose}
                    onClose={() => setConfirmClose(false)}
                    maxWidth="xs"
                    fullWidth
                    aria-labelledby="confirm-close-title"
                >
                    <DialogTitle id="confirm-close-title">Modifiche non salvate</DialogTitle>
                    <DialogContent>
                        <Typography variant="body2" color="text.secondary">
                            Hai modifiche non salvate. Uscire senza salvare?
                        </Typography>
                    </DialogContent>
                    <DialogActions sx={{ px: 3, pb: 2 }}>
                        <Button onClick={() => setConfirmClose(false)} color="inherit">Continua modifica</Button>
                        <Button
                            variant="contained"
                            color="error"
                            onClick={() => {
                                setConfirmClose(false);
                                closeEditorNow();
                            }}
                        >
                            Esci senza salvare
                        </Button>
                    </DialogActions>
                </Dialog>

                <Dialog
                    open={Boolean(deleteTarget)}
                    onClose={() => { if (!deleting) setDeleteTarget(null); }}
                    maxWidth="xs"
                    fullWidth
                    aria-labelledby="confirm-delete-title"
                >
                    <DialogTitle id="confirm-delete-title">Elimina elemento</DialogTitle>
                    <DialogContent>
                        <Typography variant="body2" color="text.secondary">
                            Eliminare "{deleteTitle}"? L'operazione non può essere annullata.
                        </Typography>
                    </DialogContent>
                    <DialogActions sx={{ px: 3, pb: 2 }}>
                        <Button onClick={() => setDeleteTarget(null)} disabled={deleting} color="inherit">Annulla</Button>
                        <Button
                            variant="contained"
                            color="error"
                            onClick={confirmDelete}
                            disabled={deleting}
                            startIcon={deleting ? <CircularProgress size={16} color="inherit" /> : null}
                        >
                            {deleting ? 'Elimino…' : 'Elimina'}
                        </Button>
                    </DialogActions>
                </Dialog>

                <Snackbar
                    open={snackbar.open}
                    autoHideDuration={2800}
                    onClose={(e, reason) => {
                        if (reason === 'clickaway') return;
                        setSnackbar((prev) => Object.assign({}, prev, { open: false }));
                    }}
                    anchorOrigin={{ vertical: 'bottom', horizontal: 'center' }}
                >
                    <Alert
                        onClose={() => setSnackbar((prev) => Object.assign({}, prev, { open: false }))}
                        severity={snackbar.severity}
                        variant="filled"
                        sx={{ width: '100%', borderRadius: 2 }}
                    >
                        {snackbar.message}
                    </Alert>
                </Snackbar>
            </ThemeProvider>
        );
    }

    const root = ReactDOM.createRoot(document.getElementById('root'));
    root.render(<App />);
})();
</script>
</body>
</html>
