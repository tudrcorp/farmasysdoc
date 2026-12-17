<?php

namespace App\Filament\Resources\ApiClients\Schemas;

use App\Enums\ApiClientAbility;
use App\Models\ApiClient;
use App\Models\Branch;
use App\Support\Inventory\ApiClientPricing;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;

class ApiClientForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Cliente API')
                    ->description('Identifica al aliado o sistema que consumirá los endpoints externos (pedidos, inventario, etc.).')
                    ->icon(Heroicon::UserGroup)
                    ->schema([
                        Grid::make([
                            'default' => 1,
                            'lg' => 2,
                        ])
                            ->schema([
                                TextInput::make('name')
                                    ->label('Nombre del cliente')
                                    ->placeholder('Ej. Droguería Central — integración ERP')
                                    ->helperText('Nombre interno para reconocer al aliado en listados y auditoría.')
                                    ->required()
                                    ->maxLength(255)
                                    ->prefixIcon(Heroicon::Tag)
                                    ->columnSpanFull(),
                            ]),
                    ])
                    ->columns(1)
                    ->columnSpanFull(),

                Section::make('Token de acceso')
                    ->description('El token Bearer se genera de forma segura al guardar. Solo se muestra una vez; cópialo y guárdalo en un gestor de secretos.')
                    ->icon(Heroicon::Key)
                    ->schema([
                        Placeholder::make('token_flow_hint')
                            ->label('')
                            ->content(new HtmlString(
                                '<div class="fi-api-token-hint rounded-2xl border border-zinc-200/80 bg-zinc-50/90 p-4 text-sm leading-relaxed text-zinc-700 shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-zinc-200">'
                                .'<p class="font-semibold text-zinc-900 dark:text-white">Flujo rápido</p>'
                                .'<ol class="mt-2 list-decimal space-y-1.5 ps-5">'
                                .'<li>Completa el nombre y opciones de abajo.</li>'
                                .'<li>Pulsa <strong>Crear</strong>: se generará un token aleatorio.</li>'
                                .'<li>En la siguiente pantalla podrás <strong>copiar</strong> el token (no volverá a mostrarse).</li>'
                                .'</ol></div>'
                            ))
                            ->visibleOn('create'),
                        Placeholder::make('token_edit_hint')
                            ->label('')
                            ->content(new HtmlString(
                                '<div class="fi-api-token-hint rounded-2xl border border-amber-200/80 bg-amber-50/90 p-4 text-sm text-amber-950 shadow-sm dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-100">'
                                .'<p class="font-semibold">El token no se puede ver de nuevo</p>'
                                .'<p class="mt-1">Para obtener credenciales nuevas, usa <strong>Regenerar token</strong> en la vista del registro.</p>'
                                .'</div>'
                            ))
                            ->visibleOn('edit'),
                    ])
                    ->columns(1)
                    ->columnSpanFull(),

                Section::make('Permisos especiales')
                    ->description('Endpoints que solo responden a los clientes que tengan el permiso marcado. Los endpoints generales (pedidos, inventario por sucursal, etc.) no cambian.')
                    ->icon(Heroicon::LockClosed)
                    ->schema([
                        CheckboxList::make('abilities')
                            ->label('Permisos')
                            ->options(ApiClientAbility::options())
                            ->in(array_keys(ApiClientAbility::options()))
                            ->helperText('Marca solo lo que este cliente necesita.')
                            ->bulkToggleable(false)
                            ->columns(1),
                    ])
                    ->columns(1)
                    ->columnSpanFull(),

                Section::make('Sucursales visibles')
                    ->description('Sucursales que esta clave puede ver en Inventario TDG y a las que puede hacer un Pedido de Medicamentos. Los demás endpoints no cambian.')
                    ->icon(Heroicon::BuildingStorefront)
                    ->schema([
                        CheckboxList::make('allowed_branch_ids')
                            ->label('Sucursales')
                            ->options(fn (?ApiClient $record): array => self::branchOptions($record))
                            ->in(fn (?ApiClient $record): array => array_map('strval', array_keys(self::branchOptions($record))))
                            ->helperText('Sin marcar ninguna, la clave no ve ninguna sucursal. Las Delicias puede verse en el inventario, pero no recibe pedidos porque de ahí sale la mercancía.')
                            ->bulkToggleable()
                            ->searchable()
                            ->columns(['default' => 1, 'lg' => 2])
                            ->dehydrateStateUsing(fn (mixed $state): array => self::normalizeBranchIds($state)),
                    ])
                    ->columns(1)
                    ->columnSpanFull(),

                Section::make('Precio para el cliente')
                    ->description('Precio que este cliente ve en el Inventario TDG: costo del producto + este porcentaje, más IVA si el producto lo lleva. No usa el precio de caja.')
                    ->icon(Heroicon::Banknotes)
                    ->schema([
                        TextInput::make('profit_percentage')
                            ->label('% de ganancia sobre el costo')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(ApiClientPricing::MAX_PERCENTAGE)
                            ->step(0.01)
                            ->suffix('%')
                            ->placeholder('Ej. 25')
                            ->nullable()
                            ->helperText('Ej.: costo $10 y 25 % → precio $12,50 (+ IVA si aplica). Vacío: el cliente no recibe precios. Cada cambio queda en la auditoría.'),
                    ])
                    ->columns(1)
                    ->columnSpanFull(),

                Section::make('Seguridad de red')
                    ->description('Restringe el uso del token a direcciones IP conocidas (opcional).')
                    ->icon(Heroicon::ShieldCheck)
                    ->schema([
                        TagsInput::make('allowed_ips')
                            ->label('IPs permitidas')
                            ->placeholder('Escribe una IPv4 o IPv6 y pulsa Enter')
                            ->helperText('Vacío: se acepta cualquier IP. Con etiquetas: solo esas IPs podrán autenticarse.')
                            ->splitKeys(['Tab', ','])
                            ->rules(['nullable', 'array'])
                            ->nullable(),
                        Toggle::make('is_active')
                            ->label('Cliente activo')
                            ->helperText('Desactiva para bloquear el acceso sin borrar el registro.')
                            ->default(true),
                    ])
                    ->columns(1)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Sucursales activas, más las inactivas que la clave ya tenga marcadas (para poder desmarcarlas).
     *
     * @return array<int, string>
     */
    public static function branchOptions(?ApiClient $record): array
    {
        $selected = $record instanceof ApiClient ? $record->allowedBranchIds() : [];

        return Branch::query()
            ->where(fn ($query) => $query->where('is_active', true)->when($selected !== [], fn ($query) => $query->orWhereIn('id', $selected)))
            ->orderBy('name')
            ->get(['id', 'name', 'is_active'])
            ->mapWithKeys(fn (Branch $branch): array => [(int) $branch->getKey() => $branch->name.($branch->is_active ? '' : ' (inactiva)')])
            ->all();
    }

    /**
     * @return list<int>
     */
    public static function normalizeBranchIds(mixed $state): array
    {
        if (! is_array($state)) {
            return [];
        }

        $ids = [];

        foreach ($state as $id) {
            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }

        $ids = array_values($ids);
        sort($ids);

        return $ids;
    }
}
