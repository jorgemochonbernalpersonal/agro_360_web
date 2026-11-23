<?php

namespace App\Http\Controllers\Api\Winery;

use App\Http\Controllers\Api\BaseApiController;
use App\Models\WineryYieldForecast;
use App\Services\YieldForecastReferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class YieldForecastController extends BaseApiController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = WineryYieldForecast::forWinery($user->id)
            ->with(['viticulturist', 'plotPlanting', 'campaign'])
            ->orderByDesc('estimation_date');

        if ($request->filled('vintage_year')) {
            $query->forVintage($request->integer('vintage_year'));
        }
        if ($request->filled('viticulturist_id')) {
            $query->where('viticulturist_id', $request->integer('viticulturist_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $perPage = $this->resolvePerPage($request, 20, 100);
        $items = $query->paginate($perPage);
        $references = new YieldForecastReferences($user);

        return $this->paginated($items, $items->map(fn ($f) => $this->format($f, $references)));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $forecast = WineryYieldForecast::forWinery($user->id)
            ->with(['viticulturist', 'plotPlanting', 'campaign'])
            ->findOrFail($id);

        return $this->success($this->format($forecast, new YieldForecastReferences($user)));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $references = new YieldForecastReferences($user);

        $validated = $request->validate($references->rules($request->input('viticulturist_id')) + [
            'vintage_year' => 'required|integer|min:1900|max:2100',
            'estimated_kg' => 'required|numeric|min:0',
            'estimation_date' => 'required|date',
            'status' => 'nullable|string|in:draft,confirmed',
            'notes' => 'nullable|string|max:1000',
        ]);

        $validated['status'] ??= 'draft';
        $validated['winery_id'] = $user->id;

        $forecast = WineryYieldForecast::create($validated);
        $forecast->load(['viticulturist', 'plotPlanting', 'campaign']);

        return $this->created($this->format($forecast, $references));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $forecast = WineryYieldForecast::forWinery($user->id)->findOrFail($id);
        $references = new YieldForecastReferences($user);

        $validated = $request->validate($references->updateRules($request, $forecast) + [
            'vintage_year' => 'sometimes|integer|min:1900|max:2100',
            'estimated_kg' => 'sometimes|numeric|min:0',
            'estimation_date' => 'sometimes|date',
            'status' => 'sometimes|string|in:draft,confirmed',
            'notes' => 'sometimes|nullable|string|max:1000',
        ]);

        $forecast->update($validated);
        $forecast->load(['viticulturist', 'plotPlanting', 'campaign']);

        return $this->success($this->format($forecast, $references));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $forecast = WineryYieldForecast::forWinery($user->id)->findOrFail($id);
        $forecast->delete();

        return $this->deleted(__('Previsión eliminada correctamente.'));
    }

    /**
     * Los nombres solo se devuelven si el viticultor sigue dentro del ámbito de la bodega: una previsión antigua con
     * referencias ajenas o con el vínculo ya retirado conserva sus identificadores, pero no expone datos de terceros.
     */
    private function format(WineryYieldForecast $f, YieldForecastReferences $references): array
    {
        return [
            'id' => $f->id,
            'viticulturist_id' => $f->viticulturist_id,
            'viticulturist_name' => $references->canReference($f->viticulturist_id) ? $f->viticulturist?->name : null,
            'plot_planting_id' => $f->plot_planting_id,
            'campaign_id' => $f->campaign_id,
            'campaign_name' => $references->canReference($f->campaign?->viticulturist_id) ? $f->campaign?->name : null,
            'vintage_year' => $f->vintage_year,
            'estimated_kg' => (float) $f->estimated_kg,
            'estimation_date' => $f->estimation_date->toDateString(),
            'status' => $f->status,
            'is_confirmed' => $f->isConfirmed(),
            'received_kg' => $f->receivedKg(),
            'execution_percentage' => $f->executionPercentage(),
            'exceeds_forecast' => $f->exceedsForecast(),
            'notes' => $f->notes,
            'created_at' => $f->created_at->toIso8601String(),
        ];
    }
}
