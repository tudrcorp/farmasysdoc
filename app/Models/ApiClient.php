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
        ];
    }

    public function hasAbility(ApiClientAbility $ability): bool
    {
        return is_array($this->abilities) && in_array($ability->value, $this->abilities, true);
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
