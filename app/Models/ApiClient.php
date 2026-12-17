<?php

namespace App\Models;

use App\Enums\ApiClientAbility;
use Database\Factories\ApiClientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ApiClient extends Model
{
    /** @use HasFactory<ApiClientFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'token_hash',
        'is_active',
        'last_used_at',
        'allowed_ips',
        'abilities',
        'allowed_branch_ids',
        'profit_percentage',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_used_at' => 'datetime',
            'allowed_ips' => 'array',
            'abilities' => 'array',
            'allowed_branch_ids' => 'array',
            'profit_percentage' => 'decimal:2',
        ];
    }

    public function hasAbility(ApiClientAbility $ability): bool
    {
        return is_array($this->abilities) && in_array($ability->value, $this->abilities, true);
    }

    /**
     * Sucursales que la clave puede ver en Inventario TDG y Pedido de Medicamentos (vacío = ninguna).
     *
     * @return list<int>
     */
    public function allowedBranchIds(): array
    {
        if (! is_array($this->allowed_branch_ids)) {
            return [];
        }

        $ids = [];

        foreach ($this->allowed_branch_ids as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $ids[(int) $id] = (int) $id;
            }
        }

        return array_values(array_filter($ids, fn (int $id): bool => $id > 0));
    }

    public function canSeeBranch(int $branchId): bool
    {
        return in_array($branchId, $this->allowedBranchIds(), true);
    }

    public static function hashToken(string $plainTextToken): string
    {
        return hash('sha256', $plainTextToken);
    }

    /**
     * Token opaco para enviar en el encabezado Authorization: Bearer …
     */
    public static function generatePlainToken(): string
    {
        return 'fd_'.bin2hex(random_bytes(32));
    }
}
