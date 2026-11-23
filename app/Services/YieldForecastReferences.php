<?php

namespace App\Services;

use App\Models\User;
use App\Models\WineryViticulturist;
use App\Models\WineryYieldForecast;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Referencias que una bodega puede usar en una previsión de rendimiento.
 *
 * Una previsión solo puede apuntar a un viticultor vinculado a la bodega (o a la propia bodega si es Productor) y a
 * una plantación y una campaña de ESE mismo viticultor. Se expresa con reglas `exists` acotadas, de modo que un
 * identificador ajeno produce exactamente el mismo error que uno inexistente y no revela su existencia.
 */
class YieldForecastReferences
{
    public const FIELDS = ['viticulturist_id', 'plot_planting_id', 'campaign_id'];

    /** @var null|list<int> */
    private ?array $viticulturistIds = null;

    public function __construct(private readonly User $winery) {}

    /**
     * @return list<int>
     */
    public function viticulturistIds(): array
    {
        return $this->viticulturistIds ??= $this->loadViticulturistIds();
    }

    public function canReference(mixed $viticulturistId): bool
    {
        return is_scalar($viticulturistId)
            && ctype_digit((string) $viticulturistId)
            && in_array((int) $viticulturistId, $this->viticulturistIds(), true);
    }

    /**
     * Reglas del alta: viticulturista vinculado y plantación y campaña del viticultor elegido.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(mixed $viticulturistId): array
    {
        $selected = $this->canReference($viticulturistId) ? (int) $viticulturistId : 0;

        return [
            'viticulturist_id' => ['required', 'integer', Rule::exists('users', 'id')->whereIn('id', $this->viticulturistIds())],
            'plot_planting_id' => ['required', 'integer', Rule::exists('plot_plantings', 'id')->where(
                fn ($query) => $query->whereIn('plot_id', fn ($plots) => $plots->select('id')->from('plots')->where('viticulturist_id', $selected))
            )],
            'campaign_id' => ['required', 'integer', Rule::exists('campaigns', 'id')->where('viticulturist_id', $selected)],
        ];
    }

    /**
     * Reglas de la modificación. Si cambia alguna referencia se valida la combinación resultante: las no enviadas
     * conservan su valor actual y se añaden a la petición. Si no cambia ninguna, solo se exige el tipo, de modo que
     * editar el contenido de una previsión antigua no depende del vínculo actual.
     *
     * @return array<string, list<mixed>>
     */
    public function updateRules(Request $request, WineryYieldForecast $forecast): array
    {
        if (! $this->changes($request->all(), $forecast)) {
            return array_fill_keys(self::FIELDS, ['sometimes', 'integer']);
        }

        $request->merge(array_diff_key($this->currentValues($forecast), $request->all()));

        return $this->rules($request->input('viticulturist_id'));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function changes(array $input, WineryYieldForecast $forecast): bool
    {
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $input) && (int) $input[$field] !== (int) $forecast->{$field}) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function currentValues(WineryYieldForecast $forecast): array
    {
        return array_combine(self::FIELDS, array_map(fn (string $field) => $forecast->{$field}, self::FIELDS));
    }

    /**
     * @return list<int>
     */
    private function loadViticulturistIds(): array
    {
        $ids = WineryViticulturist::where('winery_id', $this->winery->id)->pluck('viticulturist_id')->map(fn ($id) => (int) $id)->all();

        if ($this->winery->isProducer()) {
            $ids[] = $this->winery->id;
        }

        return array_values(array_unique($ids));
    }
}
