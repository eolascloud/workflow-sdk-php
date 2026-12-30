# Eolas Cloud Workflow SDK for PHP

Run [Eolas Cloud](https://eolas.cloud) workflows from your PHP app: a website, a WordPress plugin, a queue worker or a command-line script.

- Start runs and get their results
- Follow each step, and stream an agent's text as it's written
- Answer Human Input steps, and send files and voice messages
- Let visitors hold live voice calls, together with the [JavaScript SDK](https://www.npmjs.com/package/@eolas.cloud/workflow-sdk)
- Trigger webhooks, signed or not

It's plain PHP with no dependencies, and there's no background process to keep running.

**Contents:** [Install](#install) · [Quick start](#quick-start) · [Inputs and outputs](#inputs-and-outputs) · [Follow a run](#follow-a-run) · [Answer a step](#answer-a-step) · [Stream to a web page](#stream-to-a-web-page) · [Voice calls](#voice-calls) · [Webhooks](#webhooks) · [Errors](#errors) · [In production](#in-production) · [Laravel](#laravel) · [Test your code](#test-your-code) · [API](#api)

## Install

```bash
composer require eolas.cloud/workflow-sdk
```

You need:

- PHP 7.4 or newer, with the OpenSSL extension
- A server that can open outgoing connections to `api.eolas.cloud` on port 443. HTTP proxies aren't supported
- `allow_url_fopen` turned on, which is PHP's default, if you use [webhooks](#webhooks)

Not using Composer? See [Without Composer](#without-composer).

## Quick start

**1. Turn on the connection.** In the Eolas Cloud app, add a **Workflow SDK** node to your workflow. It needs no edges. Open it and press **Generate Keys**. You get:

- a **URL**: `wss://api.eolas.cloud/api/wf-external/<public token>`
- a **secret**, shown once. It can start runs on your account, so keep it on your server

No Eolas Cloud account yet? [Create your first workflow](https://eolas.cloud/docs/getting-started).

**2. Keep both out of your code**, for instance in environment variables:

```bash
export EOLAS_WORKFLOW_URL='wss://api.eolas.cloud/api/wf-external/…'
export EOLAS_WORKFLOW_SECRET='…'
```

**3. Run it:**

```php
<?php

use Eolas\Workflow\Client;

require 'vendor/autoload.php';

$client = new Client([
    'url' => getenv('EOLAS_WORKFLOW_URL'),
    'secret' => getenv('EOLAS_WORKFLOW_SECRET'),
]);

$result = $client->runAndWait(['city' => 'Dublin']);

echo $result->ok() ? $result->finalOutput : "It failed: $result->error";
```

`runAndWait()` waits up to 5 minutes, then cancels the run and throws a `TimeoutException`. Pass another number of seconds as the second argument.

## Inputs and outputs

**Inputs** are the workflow's [input parameters](https://eolas.cloud/docs/inputs). `['city' => 'Dublin']` becomes `{{input.city}}` in the workflow. They arrive as text, so:

| To send | Write |
|---|---|
| Text or a number | `'Dublin'`, `5` |
| Yes or no | `'true'` or `'false'`, as text |
| A list or an object | `json_encode($items)`, and read it in a Code step |

To see what a workflow takes:

```php
$info = $client->connect();
echo $info['title'];
foreach ($info['inputSchema'] as $input) {
    echo $input['key'], "\n";
}
```

**Outputs** are in the `RunResult`:

```php
$result->status;            // 'completed', 'failed' or 'cancelled'
$result->outputs['reply'];  // what the step with the key "reply" returned
$result->finalOutput;       // what the last step returned
$result->error;             // why it failed, or null
$result->runId;             // to find the run in Eolas Cloud
```

A step's key is the name you use for it in the workflow, as in `{{reply}}`. Prefer `outputs['reply']` to `finalOutput` in real code: it stays right when somebody adds a step at the end.

## Follow a run

Start the run, say what you want to hear about, then wait. Your functions are called during `wait()`.

```php
$run = $client->run(['topic' => 'solar panels']);

$run->on('node', function ($step) {
    error_log("{$step['key']}: {$step['status']}");
});
$run->on('text', function ($text) {
    echo $text['delta'];
});

$result = $run->wait(120);
```

When time runs out, `wait()` throws a `TimeoutException` and the run goes on in Eolas Cloud. Call `wait()` again to keep following it, or `$run->cancel()` to stop it.

| Event | What your function gets |
|---|---|
| `node` | `key`, `status` (`running`, `completed`, `failed`, `skipped`, `paused`), and `output` or `error` once there is one. `output` holds the first 300 characters; the result has all of it |
| `text` | `nodeKey`, `delta`: the next piece of an agent's text |
| `input` | `nodeKey`, `message`, `fields`, `type`, `requiredFiles`: [answer it](#answer-a-step) |
| `stt` | `nodeKey`: [send a recording](#answer-a-step) |
| `sttResult` | `nodeKey`, `text`: what was said in it |
| `tts` | `nodeKey`, `text`, `autoPlay`, `requireConfirmation`: a Text to Speech step speaks |
| `audio` | `nodeKey`, `base64`, `sampleRate`, `format`, `seq`: a piece of that speech. The format `raw` is 16-bit mono PCM, without a WAV header |
| `file` | `nodeKey`, `filename`, `mimeType`, `base64`: a file shown by a File Preview step |
| `error` | `message`: Eolas Cloud refused something you sent for this run |
| `finished` | the `RunResult` that `wait()` returns |
| `event` | every message, exactly as Eolas Cloud sent it |

An exception you throw in one of these functions reaches your code, and none of them is called again for this run. The run itself goes on in Eolas Cloud, unless you `cancel()` it.

## Answer a step

Some steps wait for your app. If nobody answers, the run stays there until the step's own time limit.

**Human Input.** Answer with the keys from `fields`. Without fields, answer with `input`:

```php
$run->on('input', function ($question) use ($run) {
    if ($question['type'] === 'human') {
        // $question['message'] is the question
        $run->resume($question['nodeKey'], $question['fields']
            ? ['decision' => 'send', 'note' => 'Looks good']
            : ['input' => 'Yes, go ahead']);
    }
});
```

**Files.** A Files step that asks for an upload says which names it expects in `requiredFiles`. An empty name means any file:

```php
$run->on('input', function ($question) use ($run) {
    if ($question['type'] === 'files_upload') {
        $run->resume($question['nodeKey'], ['files' => [
            ['name' => 'invoice.pdf', 'data' => base64_encode(file_get_contents('invoice.pdf'))],
        ]]);
    }
});
```

**Speech to Text.** Send a WebM, Ogg, WAV, MP3, MP4 or FLAC recording within 5 minutes, and Eolas Cloud transcribes it:

```php
$run->on('stt', function ($step) use ($run) {
    $run->sendSttAudio($step['nodeKey'], file_get_contents('question.webm'), 'audio/webm');
});
$run->on('sttResult', function ($heard) {
    echo "You said: {$heard['text']}\n";
});
```

**Text to Speech** only waits when the step is set to ask for confirmation. Say when it was played, or the run goes on by itself after 2 minutes:

```php
$run->on('tts', function ($speech) use ($run) {
    if ($speech['requireConfirmation']) {
        $run->resume($speech['nodeKey']);
    }
});
```

## Stream to a web page

Your server follows the run and passes the text on. The secret, your prompts and the other steps stay on the server:

```php
header('Content-Type: text/plain; charset=utf-8');
header('X-Accel-Buffering: no');   // nginx: don't hold the text back
while (ob_get_level()) {
    ob_end_flush();
}

$run = $client->run(['message' => $_POST['message']]);
$run->on('text', function ($text) {
    if ($text['nodeKey'] === 'reply') {
        echo $text['delta'];
        flush();
    }
});
$run->wait(120);
```

[examples/stream.php](examples/stream.php) is a complete page, with the JavaScript that shows the text.

## Voice calls

A live conversation needs sound in both directions at once, so the visitor's browser talks to Eolas Cloud itself, with the [JavaScript SDK](https://www.npmjs.com/package/@eolas.cloud/workflow-sdk). Your server decides what the call is, and gives the browser access to that one run. The workflow needs a **Realtime Speech** step.

```php
// start-call.php
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode($client->visitorAccess(['instructions' => 'You answer the phone at a tea shop.']));
```

```js
// The page
import { EolasWorkflowClient } from 'https://eolas.cloud/sdk/workflow-sdk.js';

const { url, token, inputs } = await fetch('/start-call.php', { method: 'POST' }).then(r => r.json());
const client = new EolasWorkflowClient({ url, accessToken: token, reconnect: false });
await client.connect();
const run = await client.run(inputs);
run.on('realtime', (session) => { /* microphone and speaker */ });
```

The visitor can't read or change the inputs, start another run, or see your prompts and the steps' outputs. The access works once and expires after 5 minutes.

[examples/voice-call.php](examples/voice-call.php) is a complete page, with the microphone, the transcript and a button to hang up. Browsers only allow the microphone on HTTPS pages and on `localhost`.

### People who are signed in to your app

They may start runs of their own from the browser. Sign a token for them instead. They see and control only the runs they start, but choose the inputs themselves and see every step's output:

```php
use Eolas\Workflow\Client;
use Eolas\Workflow\Token;

$url = getenv('EOLAS_WORKFLOW_URL');
$publicToken = Client::parseUrl($url)['publicToken'];

echo json_encode([
    'url' => $url,
    'token' => Token::create($publicToken, getenv('EOLAS_WORKFLOW_SECRET'), 60, 'own'),
]);
```

Leave out `'own'` only for your own dashboards: without it, the connection sees every run of the workflow.

## Webhooks

A webhook starts a run with one HTTP request and doesn't wait for the result. In the app, open the workflow, choose **Edit** and press **Generate Webhook URL**.

```php
use Eolas\Workflow\Webhook;

$started = Webhook::trigger(getenv('EOLAS_WEBHOOK_URL'), ['orderId' => 1042, 'total' => 89.5]);
echo $started['runId'];
```

With **signed requests** on (Eolas Cloud format), add the signing secret:

```php
Webhook::trigger(getenv('EOLAS_WEBHOOK_URL'), ['orderId' => 1042], [
    'signingSecret' => getenv('EOLAS_WEBHOOK_SECRET'),
]);
```

The webhook URL is a password: keep it on your server. The inputs can be up to 1 MB. See [Webhooks](https://eolas.cloud/docs/webhooks).

**Which one?** Use a webhook to start something and move on. Use the client when you need the answer, the progress, or to send something during the run.

## Errors

```php
use Eolas\Workflow\EolasException;
use Eolas\Workflow\TimeoutException;

try {
    $result = $client->runAndWait(['city' => 'Dublin'], 60);
    if (!$result->ok()) {
        error_log("Run $result->runId $result->status: $result->error");
    }
} catch (TimeoutException $error) {
    // It took over a minute, and was cancelled
} catch (EolasException $error) {
    // Eolas Cloud couldn't be reached, or refused the connection or the run
    error_log("Eolas Cloud ($error->httpStatus): " . $error->getMessage());
}
```

- A run that **fails inside the workflow** is not an exception. Check `$result->ok()`.
- A `TimeoutException` is also an `EolasException`, so catch it first.
- **Wrong options**, such as an empty secret, throw PHP's own `InvalidArgumentException`.
- Log these messages, but don't show them to visitors: they're written for you.

`httpStatus` says why Eolas Cloud refused a connection or a webhook. It's 0 for everything else, such as a refused run, a network problem or a timeout.

| Status | Meaning |
|---|---|
| 400 | Webhook: the workflow has no steps |
| 401 | The secret, or the webhook's signature, is wrong. Also check your server's clock |
| 402 | Webhook: your credits are used up |
| 403 | The Workflow SDK node doesn't allow this origin or IP address, or needs new keys |
| 404 | Eolas Cloud doesn't know this URL. Generate the keys, or the webhook URL, again |
| 409 | Webhook: this signed request was already received |
| 413 | Webhook: over 1 MB |
| 429 | Too many requests: wait a little and try again |

When your credits are used up, `run()` throws an `EolasException` that says so.

**Something else?** "Could not send to the server" or "The server closed the connection" right after you send a file or a recording usually means it was too large: see [Limits](#limits). If nothing happens after a run starts, listen to `event` to see everything Eolas Cloud sends:

```php
$run->on('event', function ($message) { error_log(json_encode($message)); });
```

## In production

### Security

- **The secret stays on the server.** Never put it in a page, an app or a repository. If it leaks, generate new keys: the old ones stop working at once.
- **Limit what visitors can start.** Every run uses your credits, so limit how often each visitor can reach the pages that start one.
- **Treat outputs as untrusted.** An agent's text can contain whatever a visitor asked it to write. Escape it with `htmlspecialchars()` before you print it in a page.
- **Restrict who can connect.** The Workflow SDK node has a list of allowed IP addresses and origins. Adding your server's IP address there also blocks your visitors' browsers, so leave it empty if you use voice calls. If you list origins, pass yours: `'origin' => 'https://www.example.com'`.

### Limits

| | |
|---|---|
| New connections | About 60 a minute from one IP address, and all your visitors share your server's. Runs on an open connection don't count |
| One message to Eolas Cloud | 4 MB: a recording or a set of files of about 3 MB |
| One message from Eolas Cloud | 24 MB |
| Tokens | Work once, for 1 hour at most |
| Runs at the same time | Set by [your plan](https://eolas.cloud/docs/plans). More runs wait their turn |

### Time limits of your web server

While `wait()` runs, it holds one PHP process and one request. nginx gives up on PHP after 60 seconds without output, unless you raise `fastcgi_read_timeout`, and PHP-FPM may have a `request_terminate_timeout`. For runs that take longer, use a queue worker or a webhook.

If your PHP process stops, the run goes on in Eolas Cloud. You can't follow it again from a new connection, so have the workflow save or send its result if you can't afford to lose it.

### Queue workers and other long-running scripts

Keep the client and call `run()` again: it uses the same connection, and connects again if that was closed in the meantime. If the connection is lost during a run you get an `EolasException`, because the SDK never starts a run twice by itself. The next `run()` connects again.

One client follows its runs one after the other. To run several at the same time, use several workers.

## Laravel

Add your keys to `config/services.php`:

```php
'eolas' => [
    'url' => env('EOLAS_WORKFLOW_URL'),
    'secret' => env('EOLAS_WORKFLOW_SECRET'),
],
```

Register the client in `AppServiceProvider`:

```php
use Eolas\Workflow\Client;

public function register(): void
{
    $this->app->bind(Client::class, fn () => new Client(config('services.eolas')));
}
```

Then ask for it wherever you need it, for instance in a queued job:

```php
public function handle(Client $eolas): void
{
    $result = $eolas->runAndWait(['order' => (string) $this->orderId], 120);
}
```

Give the job a `$timeout` longer than the one you pass to `runAndWait()`.

## Test your code

The classes aren't final, so you can replace the client in your own tests. With PHPUnit:

```php
use Eolas\Workflow\Client;
use Eolas\Workflow\RunResult;

$eolas = $this->createStub(Client::class);
$eolas->method('runAndWait')->willReturn(
    new RunResult(1, 'completed', ['reply' => 'Hello!'], 'Hello!', null)
);
```

## API

### Client

`new Client($options)`:

| Option | |
|---|---|
| `url` | Required. The URL from the Workflow SDK node |
| `secret` | Required. The secret from the same node |
| `publicToken` | Only when `url` is just a server address, such as `https://api.eolas.cloud` |
| `timeout` | Seconds to connect, and to start a run. 10 |
| `origin` | Sent to Eolas Cloud, for the node's list of allowed origins |
| `userAgent` | Names your app in the connection |
| `verifySsl` | `true`. Only turn it off for local tests |

| Method | |
|---|---|
| `connect()` | Connects, and returns `workflowId`, `title`, `inputSchema` and `tokenScopes`. `run()` does it for you |
| `run($inputs)` | Starts a run and returns a `Run` |
| `runAndWait($inputs, $seconds = 300)` | Starts a run and returns its `RunResult` |
| `hasInput($key)` | Whether the workflow has this input |
| `visitorAccess($inputs, $ttl = 300)` | `url`, `token` and `inputs` for one run in a visitor's browser. Doesn't connect |
| `url()` | The address, without a token |
| `send($message)` | Sends a message of the protocol yourself |
| `close()` | Disconnects. It also happens when `$client` goes away |
| `Client::parseUrl($url)` | Splits a URL into `baseUrl` and `publicToken` |

### Run

| | |
|---|---|
| `on($event, $function)` | Listens to an [event](#follow-a-run). Returns the run |
| `wait($seconds = 300)` | Follows the run to its end and returns the `RunResult` |
| `resume($nodeKey, $answers = [])` | [Answers a step](#answer-a-step) |
| `sendSttAudio($nodeKey, $bytes, $mimeType = 'audio/webm')` | Sends a recording to a Speech to Text step |
| `cancel()` | Stops the run. `wait()` then returns a result with the status `cancelled` |
| `$id`, `$status`, `$nodes`, `$outputs`, `$result` | What is known so far |

### The rest

| | |
|---|---|
| `RunResult` | `$runId`, `$status`, `$outputs`, `$finalOutput`, `$error`, `ok()` |
| `Token::create($publicToken, $secret, $ttl = 60, $scope = '')` | A token for one connection. The scope `'own'` limits it to the runs that connection starts |
| `Token::forVisitor($publicToken, $secret, $inputs, $ttl = 300)` | What `visitorAccess()` uses: `token` and `inputs` |
| `Webhook::trigger($url, $inputs = [], $options = [])` | Starts a run and returns `status`, `runId` and `workflowId`. Options: `signingSecret`, `headers` (name => value), `timeout` (15 seconds) |
| `Webhook::signature($signingSecret, $body)` | The `X-Eolas-Signature` header, if you send requests yourself |
| `EolasException` | `$httpStatus`, and `getMessage()` |
| `TimeoutException` | An `EolasException` for when time ran out |

Classes and methods marked `@internal` can change in any version.

## Without Composer

Copy `src/` into your project, here as `eolas/`, and load it:

```php
spl_autoload_register(function ($class) {
    if (strpos($class, 'Eolas\\Workflow\\') === 0) {
        require __DIR__ . '/eolas/' . substr($class, 15) . '.php';
    }
});
```

If you ship it inside a WordPress plugin, change the namespace in your copy, so it can't clash with another plugin that brings a different version.

## Examples

Run `composer install` in this folder and set the two environment variables from the [quick start](#quick-start). Each file explains what its workflow needs.

| Example | Try it |
|---|---|
| [run.php](examples/run.php): run any workflow from the command line | `php examples/run.php message="Hello"` |
| [stream.php](examples/stream.php): a page that shows an answer as it's written | `php -S localhost:8000 examples/stream.php` |
| [voice-call.php](examples/voice-call.php): a page to talk to a workflow | `php -S localhost:8000 examples/voice-call.php` |

For a complete product, see the [Eolas Cloud Chatbot for WordPress](https://github.com/eolascloud/eolas-chatbot-wordpress). It uses this SDK for messages, voice messages and site search, and both SDKs for live calls.

## Help

- [Live connections](https://eolas.cloud/docs/live-connections): the full guide, with the protocol and the JavaScript SDK
- [Variables](https://eolas.cloud/docs/variables), [inputs and forms](https://eolas.cloud/docs/inputs), [webhooks](https://eolas.cloud/docs/webhooks), [security](https://eolas.cloud/docs/security)
- SDKs for other languages: [JavaScript](https://github.com/eolascloud/workflow-sdk-js), [Flutter and Dart](https://github.com/eolascloud/workflow-sdk-flutter), [Rust](https://github.com/eolascloud/workflow-sdk-rust)
- [Support](https://eolas.cloud/support)

## License

[MIT](LICENSE)
