<?php

namespace Eolas\Workflow;

/** How a run ended. */
class RunResult
{
    /** @var int */
    public $runId;

    /** @var string completed, failed or cancelled. */
    public $status;

    /** @var array<string, string> Each step's output, by its key. */
    public $outputs;

    /** @var string The output of the last step that produced one. */
    public $finalOutput;

    /** @var string|null Why it failed, when Eolas Cloud said so. */
    public $error;

    public function __construct(int $runId, string $status, array $outputs, string $finalOutput, ?string $error)
    {
        $this->runId = $runId;
        $this->status = $status;
        $this->outputs = $outputs;
        $this->finalOutput = $finalOutput;
        $this->error = $error;
    }

    public function ok(): bool
    {
        return $this->status === 'completed';
    }
}
