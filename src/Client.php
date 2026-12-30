<?php

namespace Eolas\Workflow;

/**
 * A live connection from your server to one Eolas Cloud workflow.
 *
 *     $client = new Client(['url' => 'wss://api.eolas.cloud/api/wf-external/…', 'secret' => '…']);
 *     $result = $client->runAndWait(['city' => 'Dublin']);
 *     echo $result->finalOutput;
 */
class Client
{
    const VERSION = '1.0.0';

    /** @var array{workflowId: int, title: string, inputSchema: array, tokenScopes: string[]}|null Set by connect(). */
    public $info = null;

    /** @var array */
    private $options;

    /** @var string */
    private $baseUrl;

    /** @var string */
    private $publicToken;

    /** @var WebSocket|null */
    private $socket = null;

    /** @var array<int, Run> */
    private $runs = [];

    /** @var Run|null The run that was started last. */
    private $latest = null;

    /** @var Run|string|null What Eolas Cloud answered to the run being started: the run, or why not. */
    private $started = null;

    /** @var bool */
    private $starting = false;

    /**
     * @param array $options url: from the Workflow SDK step (or a server address, with publicToken);
     *                       secret: from the same step, required;
     *                       timeout: seconds to connect or start a run, default 10;
     *                       origin: sent to Eolas Cloud, for the step's list of allowed origins;
     *                       userAgent; verifySsl: default true, only turn it off for local tests.
     */
    public function __construct(array $options)
    {
        $this->options = $options + ['url' => '', 'publicToken' => '', 'secret' => '', 'timeout' => 10,
            'origin' => '', 'userAgent' => 'eolas-workflow-sdk-php/' . self::VERSION, 'verifySsl' => true];
        $parsed = self::parseUrl((string) $this->options['url']);
        $this->baseUrl = $parsed['baseUrl'];
        $this->publicToken = $this->options['publicToken'] !== '' ? (string) $this->options['publicToken'] : $parsed['publicToken'];
        if ($this->baseUrl === '' || $this->publicToken === '') {
            throw new \InvalidArgumentException('The url must look like wss://api.eolas.cloud/api/wf-external/<public token>');
        }
        if ((string) $this->options['secret'] === '') {
            throw new \InvalidArgumentException('The secret is required');
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Split a workflow URL. Accepts ws, wss, http and https, and a server address without a token.
     *
     * @return array{baseUrl: string, publicToken: string} Empty strings for what isn't there.
     */
    public static function parseUrl(string $url): array
    {
        $parts = parse_url(trim($url));
        $schemes = ['http' => 'ws', 'https' => 'wss', 'ws' => 'ws', 'wss' => 'wss'];
        $scheme = $schemes[strtolower($parts['scheme'] ?? '')] ?? '';
        if (!$parts || empty($parts['host']) || $scheme === '') {
            return ['baseUrl' => '', 'publicToken' => ''];
        }
        if (preg_match('/\.eolas\.cloud$/i', $parts['host'])) {
            $scheme = 'wss';
        }
        $path = $parts['path'] ?? '';
        $token = '';
        if (preg_match('#^(.*)/api/wf-external/([^/]+)/?$#', $path, $match)) {
            $path = $match[1];
            $token = rawurldecode($match[2]);
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        return ['baseUrl' => $scheme . '://' . $parts['host'] . $port . rtrim($path, '/'), 'publicToken' => $token];
    }

    /** The address browsers and this server connect to, without a token. */
    public function url(): string
    {
        return $this->baseUrl . '/api/wf-external/' . rawurlencode($this->publicToken);
    }

    /**
     * What a visitor's browser needs to start one run, for instance a voice call. Doesn't connect.
     * Send it to the page as JSON and use it with the JavaScript SDK (see Token::forVisitor()).
     *
     * @return array{url: string, token: string, inputs: array{sealed: string}}
     */
    public function visitorAccess(array $inputs, int $ttl = 300): array
    {
        return ['url' => $this->url()] + Token::forVisitor($this->publicToken, (string) $this->options['secret'], $inputs, $ttl);
    }

    /**
     * Open the connection. run() does it for you.
     *
     * @return array{workflowId: int, title: string, inputSchema: array, tokenScopes: string[]}
     * @throws EolasException With httpStatus 401 (wrong secret), 403 (origin or address not allowed) or 404 (unknown URL).
     */
    public function connect(): array
    {
        if ($this->socket) {
            return $this->info;
        }
        $deadline = microtime(true) + (float) $this->options['timeout'];
        for ($attempt = 1; ; $attempt++) {
            // A token works once, and two made in the same second would be the same. Spreading
            // when they expire keeps your visitors' requests apart, and allows for a slow clock.
            $token = Token::create($this->publicToken, (string) $this->options['secret'], 60 + random_int(0, 600));
            try {
                $socket = new WebSocket();
                $socket->connect($this->url() . '?t=' . rawurlencode($token), [
                    'timeout' => $this->options['timeout'],
                    'verifySsl' => $this->options['verifySsl'],
                    'origin' => $this->options['origin'],
                    'userAgent' => $this->options['userAgent'],
                ]);
                break;
            } catch (EolasException $error) {
                if ($attempt >= 3 || $error->httpStatus !== 403 || stripos($error->getMessage(), 'already used') === false) {
                    throw $error;
                }
            }
        }
        $text = $socket->receive($deadline);
        $hello = $text === null ? null : Json::decode($text);
        if (($hello['type'] ?? '') !== 'connected') {
            $socket->close();
            throw new EolasException('Eolas Cloud accepted the connection but did not say which workflow it is.');
        }
        $this->socket = $socket;
        return $this->info = [
            'workflowId' => (int) ($hello['workflow_id'] ?? 0),
            'title' => (string) ($hello['workflow_title'] ?? ''),
            'inputSchema' => is_array($hello['input_schema'] ?? null) ? $hello['input_schema'] : [],
            'tokenScopes' => is_array($hello['token_scopes'] ?? null) ? $hello['token_scopes'] : [],
        ];
    }

    /** Whether the workflow has an input with this key. Connects when needed. */
    public function hasInput(string $key): bool
    {
        return in_array($key, array_column($this->connect()['inputSchema'], 'key'), true);
    }

    /**
     * Start a run. Add listeners to it, then wait() for it.
     *
     * @throws EolasException When Eolas Cloud refuses it, for instance because your credits ran out.
     */
    public function run(array $inputs = []): Run
    {
        $this->connect();
        try { // Read what arrived since the last run: the connection may have been closed.
            while ($this->socket->hasData() && $this->handleNext(microtime(true) + 1)) {
                continue;
            }
        } catch (EolasException $error) {
            if ($this->socket) {
                throw $error; // From a listener.
            }
            $this->connect();
        }
        $this->starting = true;
        $this->started = null;
        try {
            $this->send(['type' => 'run', 'input_data' => (object) $inputs]);
            $deadline = microtime(true) + (float) $this->options['timeout'];
            while ($this->started === null) {
                if (!$this->handleNext($deadline)) {
                    throw new TimeoutException('Eolas Cloud did not start the run in time.');
                }
            }
        } finally {
            $this->starting = false;
        }
        if (is_string($this->started)) {
            throw new EolasException($this->started);
        }
        return $this->started;
    }

    /**
     * Start a run and wait for its result. A run that takes too long is cancelled.
     *
     * @throws EolasException
     */
    public function runAndWait(array $inputs = [], float $timeout = 300): RunResult
    {
        $run = $this->run($inputs);
        try {
            return $run->wait($timeout);
        } catch (TimeoutException $error) {
            $run->cancel();
            throw $error;
        }
    }

    /** Send a message of the protocol yourself. */
    public function send(array $message): void
    {
        if (!$this->socket) {
            throw new EolasException('Not connected.');
        }
        $text = Json::encode($message);
        try {
            $this->socket->send($text);
        } catch (EolasException $error) {
            $this->forget(); // The next run() connects again.
            throw $error;
        }
    }

    public function close(): void
    {
        if ($this->socket) {
            $this->socket->close();
        }
        $this->forget();
    }

    /** Without its connection a run can't be followed any more. */
    private function forget(): void
    {
        $this->socket = $this->latest = null;
        $this->runs = [];
    }

    /** @internal */
    public function follows(Run $run): bool
    {
        return ($this->runs[$run->id] ?? null) === $run;
    }

    /**
     * Receive one message and pass it to its run.
     *
     * @internal
     * @return bool False when the deadline passed first.
     */
    public function handleNext(float $deadline): bool
    {
        if (!$this->socket) {
            throw new EolasException('Not connected.');
        }
        try {
            $text = $this->socket->receive($deadline);
        } catch (EolasException $error) {
            $this->forget();
            throw $error;
        }
        if ($text === null) {
            return false;
        }
        $message = Json::decode($text) ?? [];
        $type = $message['type'] ?? '';
        $id = isset($message['run_id']) ? (int) $message['run_id'] : null;
        if ($type === 'run_started') {
            if ($this->starting && $this->started === null && $id !== null) {
                $this->started = $this->latest = $this->runs[$id] = new Run($this, $id);
            }
        } elseif ($type === 'error') {
            $reason = (string) ($message['message'] ?? 'Eolas Cloud reported an error.');
            if ($this->starting && $this->started === null && $id === null) {
                $this->started = $reason;
            } elseif ($id === null ? $this->latest : isset($this->runs[$id])) {
                $run = $id === null ? $this->latest : $this->runs[$id];
                $this->pass($run, function () use ($run, $reason) {
                    $run->handleError($reason);
                });
            }
        } elseif ($id !== null && isset($this->runs[$id])
            && (int) ($message['workflow_id'] ?? $this->info['workflowId']) === $this->info['workflowId']) {
            // Other runs of the workflow, and runs of its sub-workflows, arrive here too.
            $run = $this->runs[$id];
            $this->pass($run, function () use ($run, $message) {
                $run->handle($message);
            });
            if ($run->result !== null) {
                unset($this->runs[$id]);
            }
        }
        return true;
    }

    /** Call a run's listeners. One that throws ends the following of that run, so it can't disturb a later one. */
    private function pass(Run $run, callable $handle): void
    {
        try {
            $handle();
        } catch (\Throwable $error) {
            unset($this->runs[$run->id]);
            $this->latest = $this->latest === $run ? null : $this->latest;
            throw $error;
        }
    }
}
