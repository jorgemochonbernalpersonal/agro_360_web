<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/** @property int|null $withdrawal_period_days */
class PhytosanitaryProduct extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'active_ingredient',
        'registration_number',
        'registration_expiry_date',
        'registration_status',
        'manufacturer',
        'type',
        'toxicity_class',
        'withdrawal_period_days',
        'description',
        'active',
    ];

    protected $casts = [
        'registration_expiry_date' => 'date',
        'active' => 'boolean',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Productos que un usuario puede referenciar: los propios y el catálogo global (user_id NULL).
     * Un producto de un usuario eliminado queda también con user_id NULL y no se distingue del catálogo.
     *
     * @param mixed $query
     */
    public function scopeAvailableTo($query, int $userId)
    {
        return $query->where(fn ($owner) => $owner->whereNull('user_id')->orWhere('user_id', $userId));
    }

    public function isAvailableTo(int $userId): bool
    {
        // A partial select without user_id must not read as a global product.
        return array_key_exists('user_id', $this->attributes)
            && ($this->user_id === null || $this->user_id === $userId);
    }

    public static function availableExistsRule(int $userId): Exists
    {
        return Rule::exists('phytosanitary_products', 'id')
            ->where(fn ($query) => (new self)->scopeAvailableTo($query, $userId));
    }

    /**
     * Validación de número de registro MAPA
     * Formato esperado: ES-00000000 (ES seguido de 8 dígitos)
     */
    public static function validationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'registration_number' => ['required', 'string', 'regex:/^ES-\d{8}$/'],
            'withdrawal_period_days' => ['required', 'integer', 'min:0'],
            'active_ingredient' => ['nullable', 'string', 'max:255'],
            'manufacturer' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', 'string', 'in:herbicida,fungicida,insecticida,acaricida,nematicida,otro'],
            'toxicity_class' => ['nullable', 'string', 'in:I,II,III,IV'],
            'registration_expiry_date' => ['nullable', 'date', 'after:today'],
            'registration_status' => ['nullable', 'string', 'in:active,expired,revoked'],
            'description' => ['nullable', 'string'],
        ];
    }

    /**
     * Verificar si el registro está activo y vigente
     */
    public function isRegistrationValid(): bool
    {
        if ($this->registration_status !== 'active') {
            return false;
        }

        if ($this->registration_expiry_date && $this->registration_expiry_date < now()) {
            return false;
        }

        return true;
    }

    /**
     * Tratamientos que usan este producto
     */
    /** @return HasMany<PhytosanitaryTreatment, $this> */
    public function treatments(): HasMany
    {
        return $this->hasMany(PhytosanitaryTreatment::class, 'product_id');
    }

    /**
     * Stocks de este producto
     */
    /** @return HasMany<ProductStock, $this> */
    public function stocks(): HasMany
    {
        return $this->hasMany(ProductStock::class, 'product_id');
    }

    /**
     * Obtener stock total disponible para un usuario
     */
    public function getTotalStockForUser(int $userId): float
    {
        return $this->stocks()
            ->where('user_id', $userId)
            ->where('active', true)
            ->get()
            ->sum(fn ($stock) => $stock->getAvailableQuantity());
    }
}
