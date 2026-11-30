<?php

namespace App\Livewire\Connections;

use App\Domain\BrokerFeed\Credentials\BrokerCredential;
use App\Domain\BrokerFeed\Credentials\BrokerCredentialChange;
use App\Domain\BrokerFeed\Credentials\CredentialCatalog;
use App\Domain\BrokerFeed\Credentials\CredentialService;
use App\Domain\BrokerFeed\Credentials\KeysHealth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Livewire\Component;

/**
 * Broker connections (docs/api-work/19_BROKER_CONNECTIONS.md): every API key, its status from the Feed Guard, and
 * "Replace key…" — write-only (a saved secret is never shown again), your password on every change.
 */
final class ConnectionsPage extends Component
{
    public ?string $editing = null;

    /** @var array<string, string> the values being typed; cleared after every save or cancel */
    public array $values = [];

    public string $password = '';

    public function edit(string $slot): void
    {
        if (CredentialCatalog::managed($slot) === null) {
            return;
        }
        $this->resetErrorBag();
        $this->editing = $slot;
        $this->values = [];
        $this->password = '';
    }

    public function cancel(): void
    {
        $this->editing = null;
        $this->values = [];
        $this->password = '';
    }

    public function save(CredentialService $credentials): void
    {
        $this->resetErrorBag();
        $user = auth()->user();
        $limiter = 'connections-password:'.$user->id;
        if (RateLimiter::tooManyAttempts($limiter, 5)) {
            $this->addError('password', 'Too many wrong passwords. Try again in '.RateLimiter::availableIn($limiter).' s.');

            return;
        }
        if (! Hash::check($this->password, $user->password)) {
            RateLimiter::hit($limiter, 60);
            $this->password = '';
            $this->addError('password', 'Wrong password. Nothing was saved.');

            return;
        }
        RateLimiter::clear($limiter);
        try {
            $change = $credentials->replace((string) $this->editing, $this->values, $user->id);
        } catch (InvalidArgumentException $e) {
            $this->password = '';
            $this->addError('values', $e->getMessage());

            return;
        }
        Log::info('broker key replaced', ['slot' => $change->slot, 'user' => $user->id, 'last4' => $change->new_last4]);
        $label = CredentialCatalog::slots()[$change->slot]['label'];
        $this->cancel();
        session()->flash('connections_saved', $label.' saved (····'.$change->new_last4.'). Sentinel uses it from the next call; the status below updates within a minute.');
    }

    public function render(KeysHealth $health)
    {
        return view('livewire.connections.connections-page', [
            'slots' => CredentialCatalog::slots(),
            'saved' => BrokerCredential::query()->get(['slot', 'key_last4', 'updated_by', 'updated_at'])->keyBy('slot'),
            'health' => $health->read(),
            'history' => BrokerCredentialChange::query()->orderByDesc('id')->limit(20)->get(),
        ]);
    }
}
