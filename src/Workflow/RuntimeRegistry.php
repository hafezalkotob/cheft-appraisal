<?php

namespace Cheft\Appraisal\Workflow;

use Closure;
use DomainException;
use InvalidArgumentException;

/** Exact runtime contracts pin handler, guard and effect meaning for published versions. */
final class RuntimeRegistry
{
    private array $runtimes = [];

    public function registerRuntime(string $contract): self
    {
        $this->validateKey($contract);
        if (isset($this->runtimes[$contract])) {
            throw new DomainException('A runtime contract cannot be replaced.');
        }
        $this->runtimes[$contract] = ['handlers' => [], 'guards' => [], 'effects' => []];

        return $this;
    }

    public function registerHandler(string $contract, string $key, int $version, StepHandler $handler): self
    {
        if ($version < 1) {
            throw new InvalidArgumentException('A handler version must be positive.');
        }

        return $this->register($contract, 'handlers', $key.':'.$version, $handler);
    }

    /** Guard signature: (ExecutionContext, string action, array input): bool. */
    public function registerGuard(string $contract, string $key, Closure $guard): self
    {
        return $this->register($contract, 'guards', $key, $guard);
    }

    /** Effect signature: (ExecutionContext, string action, array input): void. */
    public function registerEffect(string $contract, string $key, Closure $effect): self
    {
        return $this->register($contract, 'effects', $key, $effect);
    }

    public function requireRuntime(string $contract): void
    {
        if (! isset($this->runtimes[$contract])) {
            throw new DomainException('The published runtime contract is unavailable: '.$contract);
        }
    }

    public function handler(string $contract, string $key, int $version): StepHandler
    {
        return $this->resolve($contract, 'handlers', $key.':'.$version);
    }

    public function guard(string $contract, string $key): Closure
    {
        return $this->resolve($contract, 'guards', $key);
    }

    public function effect(string $contract, string $key): Closure
    {
        return $this->resolve($contract, 'effects', $key);
    }

    private function register(string $contract, string $group, string $key, StepHandler|Closure $handler): self
    {
        $this->requireRuntime($contract);
        $this->validateKey($key, $group === 'handlers' ? 120 : 100);
        if (isset($this->runtimes[$contract][$group][$key])) {
            throw new DomainException('A registered runtime behavior cannot be replaced.');
        }
        $this->runtimes[$contract][$group][$key] = $handler;

        return $this;
    }

    private function resolve(string $contract, string $group, string $key): StepHandler|Closure
    {
        $this->requireRuntime($contract);

        return $this->runtimes[$contract][$group][$key]
            ?? throw new DomainException('A published runtime behavior is unavailable: '.$key);
    }

    private function validateKey(string $key, int $max = 100): void
    {
        if (strlen($key) > $max || ! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/', $key)) {
            throw new InvalidArgumentException('Invalid runtime behavior key.');
        }
    }
}
