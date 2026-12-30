<?php

namespace Eolas\Workflow;

/**
 * One run of a workflow. Listeners are called while you wait().
 *
 * Events, with the same names and fields as in the JavaScript SDK:
 *
 * - node       key, status (running, completed, failed, skipped, paused), output (its first
 *              300 characters: the result has all of it), error
 * - text       nodeKey, delta: an agent's text as it's written
 * - input      nodeKey, message, fields, type, requiredFiles: answer with resume()
 * - stt        nodeKey: answer with sendSttAudio()
 * - sttResult  nodeKey, text
 * - tts        nodeKey, text, autoPlay, requireConfirmation: the run waits until you resume()
 *              the step, or two minutes
 * - audio      nodeKey, base64, sampleRate, format, seq: a piece of a Text to Speech step's audio
 * - file       nodeKey, filename, mimeType, base64
 * - error      message: Eolas Cloud refused something you sent for this run
 * - finished   RunResult
 * - event      every message, as Eolas Cloud sent it
 */
class Run
{
    /** @var int */
    public $id;

    /** @var string running, paused, completed, failed or cancelled. */
    public $status = 'running';

    /** @var array<string, array> What is known of each step, by its key. */
    public $nodes = [];

    /** @var array<string, string> */
    public $outputs = [];

    /** @var RunResult|null Set once the run has ended. */
    public $result = null;

    /** @var Client */
    private $client;

    /** @var array<string, callable[]> */
    private $listeners = [];

    /** @internal Use Client::run(). */
    public function __construct(Client $client, int $id)
    {
        $this->client = $client;
        $this->id = $id;
    }

    /** Listen to an event. An exception thrown in a listener reaches you, and ends the following of this run. */
    public function on(string $event, callable $listener): self
    {
        $this->listeners[$event][] = $listener;
        return $this;
    }

    /**
     * Follow the run until it ends.
     *
     * @param float $timeout Seconds.
     * @throws TimeoutException When it's still going. It keeps running in Eolas Cloud unless you cancel() it.
     */
    public function wait(float $timeout = 300): RunResult
    {
        $deadline = microtime(true) + $timeout;
        while ($this->result === null) {
            if (!$this->client->follows($this)) {
                throw new EolasException('This run is no longer followed: its connection ended, or one of your listeners threw an exception.');
            }
            if (!$this->client->handleNext($deadline)) {
                throw new TimeoutException('The run did not finish in time.');
            }
        }
        return $this->result;
    }

    /** Answer a step that waits for a person. */
    public function resume(string $nodeKey, array $answers = []): void
    {
        $this->send('resume', ['node_key' => $nodeKey, 'input_data' => (object) $answers]);
    }

    /**
     * Give a Speech to Text step its recording.
     *
     * @param string $audio The bytes of a WebM, Ogg, WAV, MP3, MP4 or FLAC file.
     */
    public function sendSttAudio(string $nodeKey, string $audio, string $mimeType = 'audio/webm'): void
    {
        $this->send('stt_audio', ['node_key' => $nodeKey, 'audio_b64' => base64_encode($audio), 'mime_type' => $mimeType]);
    }

    public function cancel(): void
    {
        $this->send('cancel');
    }

    private function send(string $type, array $fields = []): void
    {
        $this->client->send(['type' => $type, 'run_id' => $this->id] + $fields);
    }

    /** @param mixed $payload */
    private function emit(string $event, $payload): void
    {
        foreach ($this->listeners[$event] ?? [] as $listener) {
            $listener($payload);
        }
    }

    private function setNode(string $key, array $changes): void
    {
        $node = $changes + ($this->nodes[$key] ?? []) + ['key' => $key];
        unset($this->nodes[$key]); // Keeps the steps in the order they finished.
        $this->nodes[$key] = $node;
        $this->emit('node', $node);
    }

    /** @internal */
    public function handleError(string $message): void
    {
        $this->emit('error', ['message' => $message]);
    }

    /** @internal */
    public function handle(array $message): void
    {
        if ($this->result !== null) {
            return;
        }
        $this->emit('event', $message);
        $key = (string) ($message['node_key'] ?? '');
        switch ($message['type'] ?? '') {
            case 'node_started':
                $this->setNode($key, ['status' => 'running']);
                break;
            case 'node_completed':
                $output = (string) ($message['output_preview'] ?? '');
                $this->outputs[$key] = $output;
                $this->setNode($key, ['status' => 'completed', 'output' => $output]);
                break;
            case 'node_failed':
                $this->setNode($key, ['status' => 'failed', 'error' => (string) ($message['error'] ?? '')]);
                break;
            case 'node_skipped':
                $this->setNode($key, ['status' => 'skipped']);
                break;
            case 'node_paused':
                $this->setNode($key, ['status' => 'paused']);
                $this->emit('input', [
                    'nodeKey' => $key,
                    'message' => (string) ($message['message'] ?? ''),
                    'fields' => $message['form_fields'] ?? [],
                    'type' => (string) ($message['pause_type'] ?? $message['node_type'] ?? 'human'),
                    'requiredFiles' => $message['required_files'] ?? [],
                ]);
                break;
            case 'node_stt':
                $this->emit('stt', ['nodeKey' => $key]);
                break;
            case 'stt_result':
                $this->emit('sttResult', ['nodeKey' => $key, 'text' => (string) ($message['text'] ?? '')]);
                break;
            case 'node_tts':
                $this->emit('tts', [
                    'nodeKey' => $key,
                    'text' => (string) ($message['text'] ?? ''),
                    'autoPlay' => (bool) ($message['auto_play'] ?? true),
                    'requireConfirmation' => (bool) ($message['require_confirmation'] ?? false),
                ]);
                break;
            case 'node_text_chunk':
                $this->emit('text', ['nodeKey' => $key, 'delta' => (string) ($message['delta'] ?? '')]);
                break;
            case 'node_event':
                if (($message['stream'] ?? '') === 'audio' && ($message['node_type'] ?? '') === 'tts' && !empty($message['payload_b64'])) {
                    $this->emit('audio', [
                        'nodeKey' => $key,
                        'base64' => (string) $message['payload_b64'],
                        'sampleRate' => (int) ($message['sample_rate'] ?? 22050),
                        'format' => (string) ($message['audio_format'] ?? 'raw'),
                        'seq' => (int) ($message['seq'] ?? 0),
                    ]);
                }
                break;
            case 'node_file_preview':
                $this->emit('file', [
                    'nodeKey' => $key,
                    'filename' => (string) ($message['filename'] ?? ''),
                    'mimeType' => (string) ($message['mime_type'] ?? ''),
                    'base64' => (string) ($message['file_data'] ?? ''),
                ]);
                break;
            case 'workflow_paused':
                $this->status = 'paused';
                break;
            case 'workflow_resumed':
                $this->status = 'running';
                break;
            case 'workflow_completed':
            case 'workflow_cancelled':
                $this->finish($message);
                break;
        }
    }

    private function finish(array $message): void
    {
        $this->status = $message['type'] === 'workflow_cancelled' ? 'cancelled' : (string) ($message['status'] ?? 'completed');
        foreach ($message['outputs'] ?? [] as $key => $output) { // Complete, where the steps' events may be shortened.
            $this->outputs[$key] = (string) $output;
        }
        $final = '';
        foreach ($this->nodes as $key => $node) {
            if ($node['status'] === 'completed' && ($this->outputs[$key] ?? '') !== '') {
                $final = $this->outputs[$key];
            }
        }
        $error = (string) ($message['error'] ?? '');
        if ($error === '' && $this->status === 'failed') { // Eolas Cloud said it when the step failed.
            $error = (string) (array_column($this->nodes, 'error')[0] ?? '');
        }
        $this->result = new RunResult($this->id, $this->status, $this->outputs, $final, $error === '' ? null : $error);
        $this->emit('finished', $this->result);
    }
}
