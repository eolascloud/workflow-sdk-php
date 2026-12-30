<?php
/**
 * A page where visitors talk to your workflow. The PHP SDK gives each visitor access to one run;
 * the JavaScript SDK holds the conversation in their browser.
 *
 * The workflow needs a Realtime Speech step.
 *
 *     composer install
 *     export EOLAS_WORKFLOW_URL='wss://api.eolas.cloud/api/wf-external/…'
 *     export EOLAS_WORKFLOW_SECRET='…'
 *     php -S localhost:8000 examples/voice-call.php
 *
 * Then open http://localhost:8000. On a real site the page needs HTTPS, or the browser won't
 * allow the microphone.
 */

use Eolas\Workflow\Client;

require __DIR__ . '/../vendor/autoload.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Every call uses your credits. On a real site, limit how many each visitor can start.
    $client = new Client([
        'url' => (string) getenv('EOLAS_WORKFLOW_URL'),
        'secret' => (string) getenv('EOLAS_WORKFLOW_SECRET'),
    ]);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    // The visitor can't read or change these inputs.
    echo json_encode($client->visitorAccess([
        'instructions' => 'You answer the phone at Fern & Kettle, a shop for plants and tea.',
    ]));
    return;
}
?>
<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width">
<title>Talk to us</title>
<style>
  body { font: 18px/1.5 system-ui; max-width: 36rem; margin: 3rem auto; padding: 0 1rem }
  button { font: inherit; padding: .8rem 1.4rem; border-radius: 2rem; border: 0; background: #14532d; color: #fff; touch-action: none; user-select: none }
  button:disabled { opacity: .5 }
</style>
<h1>Talk to us</h1>
<button id="call">Start the call</button>
<button id="talk" hidden>Hold to talk</button>
<p id="status" role="status"></p>
<div id="transcript"></div>

<script type="module">
import { EolasWorkflowClient, floatTo16BitPcm, pcm16ToFloat } from 'https://eolas.cloud/sdk/workflow-sdk.js';

const $ = (id) => document.getElementById(id);
const RATE = 24000; // What Eolas Cloud sends and expects.
let audio, playAt = 0, playing = [];

$('call').onclick = async () => {
  $('call').disabled = true;
  $('status').textContent = 'Connecting…';
  try {
    audio = new AudioContext({ sampleRate: RATE });
    const mic = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } });
    const response = await fetch(location.href, { method: 'POST' });
    if (!response.ok) throw new Error('The call could not start.');
    const { url, token, inputs } = await response.json();

    // The token works once, so there is no reconnecting.
    const client = new EolasWorkflowClient({ url, accessToken: token, reconnect: false });
    await client.connect();
    const run = await client.run(inputs);
    client.on('close', () => hangUp(mic, 'The call has ended.'));
    run.on('realtime', (session) => talk(session, mic));
    run.on('finished', () => client.close());
  } catch (error) {
    $('status').textContent = error.message;
    $('call').disabled = false;
  }
};

async function talk(session, mic) {
  session.on('audio', ({ data, sampleRate }) => play(pcm16ToFloat(data), sampleRate));
  session.on('transcript', ({ index, speaker, text }) => {
    let line = $('turn' + index);
    if (!line) {
      line = document.createElement('p');
      line.id = 'turn' + index;
      $('transcript').append(line);
    }
    line.textContent = (speaker === 'user' ? 'You: ' : 'Us: ') + text;
  });
  await session.start();

  // Microphone → session, while the button is held down.
  let talking = false;
  const worklet = `registerProcessor('mic', class extends AudioWorkletProcessor {
    process([[samples]]) { if (samples) this.port.postMessage(samples.slice()); return true; }
  })`;
  await audio.audioWorklet.addModule(URL.createObjectURL(new Blob([worklet], { type: 'text/javascript' })));
  const node = new AudioWorkletNode(audio, 'mic', { numberOfOutputs: 0 });
  node.port.onmessage = ({ data }) => { if (talking && !session.ended) session.sendAudio(floatTo16BitPcm(data)); };
  audio.createMediaStreamSource(mic).connect(node);

  $('talk').onpointerdown = (event) => {
    $('talk').setPointerCapture(event.pointerId);
    if (stopPlaying()) session.interrupt();
    talking = true;
    $('status').textContent = 'Listening…';
  };
  $('talk').onpointerup = $('talk').onpointercancel = () => {
    if (!talking) return;
    talking = false;
    session.commit(); // Now the assistant answers.
    $('status').textContent = '';
  };
  $('talk').hidden = false;
  $('status').textContent = '';
  $('call').textContent = 'Hang up';
  $('call').disabled = false;
  $('call').onclick = () => session.end();
}

function play(samples, sampleRate) {
  const buffer = audio.createBuffer(1, samples.length, sampleRate);
  buffer.copyToChannel(samples, 0);
  const source = audio.createBufferSource();
  source.buffer = buffer;
  source.connect(audio.destination);
  playAt = Math.max(playAt, audio.currentTime + 0.05);
  source.start(playAt);
  playAt += buffer.duration;
  playing.push(source);
  source.onended = () => { playing = playing.filter((other) => other !== source); };
}

function stopPlaying() {
  const wasPlaying = playing.length > 0;
  playing.forEach((source) => source.stop());
  playing = [];
  playAt = 0;
  return wasPlaying;
}

function hangUp(mic, message) {
  mic.getTracks().forEach((track) => track.stop());
  stopPlaying();
  $('talk').hidden = true;
  $('call').hidden = true;
  $('status').textContent = message;
}
</script>
