<?php
/**
 * Runs a workflow and prints its text while it's being written.
 *
 *     composer install
 *     export EOLAS_WORKFLOW_URL='wss://api.eolas.cloud/api/wf-external/…'
 *     export EOLAS_WORKFLOW_SECRET='…'
 *     php examples/run.php message="Hello there"
 */

use Eolas\Workflow\Client;
use Eolas\Workflow\EolasException;

require __DIR__ . '/../vendor/autoload.php';

// message="Hello there" becomes {{input.message}} in the workflow.
$inputs = [];
foreach (array_slice($argv, 1) as $argument) {
    [$key, $value] = explode('=', $argument, 2) + [1 => ''];
    $inputs[$key] = $value;
}

try {
    $client = new Client([
        'url' => (string) getenv('EOLAS_WORKFLOW_URL'),
        'secret' => (string) getenv('EOLAS_WORKFLOW_SECRET'),
    ]);
    $info = $client->connect();
    echo $info['title'], ' takes: ', implode(', ', array_column($info['inputSchema'], 'key')) ?: 'no inputs', "\n\n";

    $run = $client->run($inputs);
    $run->on('node', function ($step) {
        echo "\n[{$step['key']}: {$step['status']}]\n";
    });
    $run->on('text', function ($text) {
        echo $text['delta'];
    });
    $run->on('input', function ($question) use ($run) {
        $answers = [];
        echo "\n{$question['message']}\n";
        foreach ($question['fields'] as $field) {
            echo $field['label'] ?? $field['key'], ': ';
            $answers[$field['key']] = trim((string) fgets(STDIN));
        }
        $run->resume($question['nodeKey'], $answers);
    });

    $result = $run->wait(300);
    echo "\n{$result->status}: ", $result->error ?? $result->finalOutput, "\n";
} catch (EolasException | InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
