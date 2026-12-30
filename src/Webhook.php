<?php

namespace Eolas\Workflow;

/** Starts a run with one HTTP request, without waiting for its result. */
class Webhook
{
    /**
     * @param string $url     The workflow's webhook URL. Treat it like a password.
     * @param array  $inputs  Become {{input.<key>}} in the workflow.
     * @param array  $options signingSecret (when "signed requests" is on, Eolas Cloud format), headers
     *                        (name => value), timeout (seconds, default 15).
     * @return array{status: string, runId: int, workflowId: int}
     * @throws EolasException With httpStatus: 401 bad signature, 402 out of credits, 429 limit reached.
     */
    public static function trigger(string $url, array $inputs = [], array $options = []): array
    {
        if (!preg_match('#^https?://#i', $url)) {
            throw new \InvalidArgumentException('The webhook URL must start with https://');
        }
        $body = Json::encode((object) $inputs);
        $headers = ['Content-Type' => 'application/json'] + ($options['headers'] ?? []);
        if (!empty($options['signingSecret'])) {
            $headers['X-Eolas-Signature'] = self::signature($options['signingSecret'], $body);
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = str_replace(["\r", "\n"], '', "$name: $value");
        }
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $lines),
            'content' => $body,
            'timeout' => (float) ($options['timeout'] ?? 15),
            'ignore_errors' => true,
            'follow_location' => 0,
        ]]);
        $stream = @fopen($url, 'r', false, $context);
        if (!$stream) {
            throw new EolasException('Could not reach the webhook.');
        }
        $answer = stream_get_contents($stream);
        $meta = stream_get_meta_data($stream);
        fclose($stream);
        $status = preg_match('#^HTTP/\S+\s+(\d{3})#', (string) ($meta['wrapper_data'][0] ?? ''), $match) ? (int) $match[1] : 0;
        $result = Json::decode((string) $answer) ?? [];
        if ($status < 200 || $status > 299) {
            throw EolasException::http($status, (string) ($result['error'] ?? "The webhook failed with HTTP $status."));
        }
        return [
            'status' => (string) ($result['status'] ?? ''),
            'runId' => (int) ($result['run_id'] ?? 0),
            'workflowId' => (int) ($result['workflow_id'] ?? 0),
        ];
    }

    /** The X-Eolas-Signature header for a body you send yourself. Sign exactly what you send. */
    public static function signature(string $signingSecret, string $body): string
    {
        $time = time();
        return "t=$time,v1=" . hash_hmac('sha256', "$time.$body", $signingSecret);
    }
}
