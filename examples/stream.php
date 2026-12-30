<?php
/**
 * A page where visitors ask a question and see the answer while it's being written.
 *
 * The workflow needs an input called "message" and an AI Agent step called "reply".
 *
 *     composer install
 *     export EOLAS_WORKFLOW_URL='wss://api.eolas.cloud/api/wf-external/…'
 *     export EOLAS_WORKFLOW_SECRET='…'
 *     php -S localhost:8000 examples/stream.php
 *
 * Then open http://localhost:8000.
 */

use Eolas\Workflow\Client;
use Eolas\Workflow\EolasException;

require __DIR__ . '/../vendor/autoload.php';

const REPLY = 'reply'; // The key of the step that writes the answer.

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $message = trim((string) ($_POST['message'] ?? ''));
    if ($message === '' || strlen($message) > 2000) {
        http_response_code(400);
        return;
    }
    // Every answer uses your credits. On a real site, limit how many each visitor can ask for.
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Accel-Buffering: no'); // Lets nginx pass each piece on straight away.
    while (ob_get_level()) {
        ob_end_flush();
    }
    try {
        $client = new Client([
            'url' => (string) getenv('EOLAS_WORKFLOW_URL'),
            'secret' => (string) getenv('EOLAS_WORKFLOW_SECRET'),
        ]);
        $streamed = false;
        $run = $client->run(['message' => $message]);
        $run->on('text', function ($text) use (&$streamed) {
            if ($text['nodeKey'] === REPLY) {
                $streamed = true;
                echo $text['delta'];
                flush();
            }
        });
        $result = $run->wait(120);
        if (!$streamed) {
            echo $result->outputs[REPLY] ?? 'Sorry, there is no answer.';
        }
    } catch (EolasException $error) {
        error_log('Eolas Cloud: ' . $error->getMessage()); // For you, not for visitors.
        echo 'Sorry, something went wrong. Please try again.';
    }
    return;
}
?>
<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width">
<title>Ask us</title>
<style>
  body { font: 18px/1.5 system-ui; max-width: 36rem; margin: 3rem auto; padding: 0 1rem }
  form { display: flex; gap: .5rem }
  input { flex: 1; font: inherit; padding: .6rem .8rem }
  button { font: inherit; padding: .6rem 1.2rem; border: 0; border-radius: .4rem; background: #14532d; color: #fff }
  #answer { white-space: pre-wrap }
</style>
<h1>Ask us</h1>
<form>
  <input name="message" aria-label="Your question" maxlength="500" required>
  <button>Ask</button>
</form>
<p id="answer" aria-live="polite"></p>

<script>
const form = document.querySelector('form'), answer = document.getElementById('answer');
form.onsubmit = async (event) => {
  event.preventDefault();
  form.querySelector('button').disabled = true;
  answer.textContent = '…';
  try {
    const response = await fetch(location.href, { method: 'POST', body: new FormData(form) });
    if (!response.ok) throw new Error();
    const reader = response.body.getReader(), decoder = new TextDecoder();
    let text = '';
    for (let part; !(part = await reader.read()).done;) {
      text += decoder.decode(part.value, { stream: true });
      answer.textContent = text; // textContent, so the answer can never run as HTML.
    }
  } catch {
    answer.textContent = 'Sorry, something went wrong. Please try again.';
  }
  form.querySelector('button').disabled = false;
};
</script>
