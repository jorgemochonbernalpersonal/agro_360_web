<?php

namespace App\Livewire\Shared;

use App\Livewire\Concerns\WithOwnershipRules;
use App\Livewire\Concerns\WithToastNotifications;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Component;

abstract class AbstractCreate extends Component
{
    use WithOwnershipRules, WithToastNotifications;

    public function save(): mixed
    {
        $this->validate();
        // Envuelve el alta del modelo y su movimiento de stock asociado en una
        // única transacción: si el servicio de stock lanza (p. ej. "volumen
        // insuficiente") tras crear el modelo, el rollback también deshace el
        // insert y no queda una fila huérfana sin su movimiento correspondiente.
        DB::transaction(fn () => $this->performCreate());
        $this->toastSuccess($this->successMessage());

        return redirect()->route($this->resolveIndexRoute());
    }

    public function render(): View
    {
        return view($this->resolveViewName(), $this->viewData())
            ->layout('layouts.app');
    }

    abstract protected function rules(): array;

    abstract protected function performCreate(): void;

    abstract protected function successMessage(): string;

    abstract protected function indexRoute(): string;

    protected function viewData(): array
    {
        return [];
    }

    /**
     * Column on the created model that holds the owning user's id.
     * Override per role (e.g. 'viticulturist_id'). Defaults to 'user_id'.
     */
    protected function ownerColumn(): string
    {
        return 'user_id';
    }

    /**
     * The authenticated user's id, for stamping ownership in performCreate().
     */
    protected function ownerId(): int
    {
        return (int) Auth::id();
    }

    /**
     * Resolve the index route respecting the producer role prefix.
     * Winery components return 'winery.foo.index' — if the user is a producer
     * and a matching 'producer.foo.index' route exists, redirect there instead.
     * The suffix goes through producerRouteSuffix() so aliased modules resolve too.
     */
    protected function resolveIndexRoute(): string
    {
        $route = $this->indexRoute();

        if (Auth::user()?->isProducer() && str_starts_with($route, 'winery.')) {
            $producerRoute = 'producer.'.producerRouteSuffix(Str::after($route, 'winery.'));
            if (\Illuminate\Support\Facades\Route::has($producerRoute)) {
                return $producerRoute;
            }
        }

        return $route;
    }

    protected function resolveViewName(): string
    {
        $relative = str_replace('App\\Livewire\\', '', static::class);

        return 'livewire.'.implode('.', array_map(
            fn (string $part) => Str::kebab($part),
            explode('\\', $relative),
        ));
    }
}
