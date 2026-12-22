<?php

namespace App\Filament\Resources\Rols\Schemas;

use App\Models\Branch;
use App\Models\User;
use App\Support\Filament\FarmaadminMenuAccessCatalog;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

class RolForm
{
    /**
     * @var array<string, array{description: string, icon: Heroicon}>
     */
    private const GROUP_META = [
        'General' => [
            'description' => 'Accesos globales del panel.',
            'icon' => Heroicon::Home,
        ],
        'Operaciones' => [
            'description' => 'Flujos diarios de ventas, compras y pedidos.',
            'icon' => Heroicon::ClipboardDocumentList,
        ],
        'Aliados Comerciales' => [
            'description' => 'Gestión de aliados y módulos vinculados.',
            'icon' => Heroicon::BuildingOffice2,
        ],
        'Inventario' => [
            'description' => 'Existencias, movimientos y abastecimiento.',
            'icon' => Heroicon::ArchiveBox,
        ],
        'Configuración' => [
            'description' => 'Parámetros administrativos y de sistema.',
            'icon' => Heroicon::Cog6Tooth,
        ],
        'Marketing' => [
            'description' => 'Campañas, contenidos y segmentación.',
            'icon' => Heroicon::Megaphone,
        ],
        'Compras y Cuentas por pagar' => [
            'description' => 'Compras, proveedores, cuentas por pagar, libros y retenciones.',
            'icon' => Heroicon::ShoppingCart,
        ],
        'Ventas y Facturación' => [
            'description' => 'Clientes, libro de ventas y reportes X / Z.',
            'icon' => Heroicon::DocumentText,
        ],
        'Recursos Humanos' => [
            'description' => 'Empleados, nómina, reclutamiento, capacitaciones y egresos.',
            'icon' => Heroicon::UserGroup,
        ],
        'Reportes' => [
            'description' => 'Reportes del sistema y agente IA.',
            'icon' => Heroicon::ChartBar,
        ],
    ];

    /**
     * Permisos que no se asignan desde la ficha del rol: el inicio lo ven todos, y metas de
     * ventas y la gestión de roles son solo del administrador.
     */
    private const NOT_ASSIGNABLE = ['dashboard', 'branch_sales_goals', 'roles'];

    /**
     * Un grupo por cada grupo del catálogo: un grupo nuevo aparece solo y ninguno queda oculto.
     *
     * @return array<string, string> ruta del estado => grupo
     */
    public static function groupStatePaths(): array
    {
        $paths = [];

        foreach (FarmaadminMenuAccessCatalog::groups() as $group) {
            $paths['menu_group_'.Str::slug($group, '_')] = $group;
        }

        return $paths;
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Datos del rol')
                    ->description('Define el nombre funcional del rol y su estado operativo.')
                    ->icon(Heroicon::Identification)
                    ->schema([
                        Grid::make([
                            'default' => 1,
                            'lg' => 2,
                        ])
                            ->schema([
                                TextInput::make('name')
                                    ->label('Nombre del rol')
                                    ->required()
                                    ->maxLength(120)
                                    ->unique(ignoreRecord: true)
                                    ->dehydrateStateUsing(fn (?string $state): string => mb_strtoupper(trim((string) $state)))
                                    ->placeholder('Ej. VENTAS, CAJA, MARKETING')
                                    ->helperText('Se recomienda usar un nombre corto, único y en mayúsculas.')
                                    ->live(onBlur: true)
                                    ->columnSpan(1),
                                Toggle::make('is_active')
                                    ->label('Rol activo')
                                    ->default(true)
                                    ->helperText('Solo roles activos estarán disponibles al crear o editar usuarios.')
                                    ->columnSpan(1),
                            ]),
                        TextInput::make('description')
                            ->label('Descripción')
                            ->maxLength(255)
                            ->placeholder('Ej. Equipo comercial con acceso a ventas, clientes y caja.')
                            ->columnSpanFull(),
                    ])
                    ->columns(1)
                    ->columnSpanFull(),

                Section::make('Sucursales de alcance')
                    ->description('Opcional. Los usuarios con este rol heredarán acceso operativo a las sucursales marcadas (además de su sucursal propia o las de Gerencia, si aplica). Roles ADMINISTRADOR y DELIVERY siguen sin filtro por sucursal.')
                    ->icon(Heroicon::BuildingOffice2)
                    ->schema([
                        CheckboxList::make('branch_ids')
                            ->label('Sucursales permitidas')
                            ->helperText('Puede seleccionar una o varias. Si no marca ninguna, el alcance sigue dependiendo solo de la sucursal del usuario.')
                            ->options(fn (): array => Branch::query()
                                ->where('is_active', true)
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->searchable()
                            ->bulkToggleable()
                            ->columns(2)
                            ->hidden(fn (Get $get): bool => in_array(
                                mb_strtoupper(trim((string) ($get('name') ?? ''))),
                                ['ADMINISTRADOR', 'DELIVERY'],
                                true,
                            ))
                            ->dehydrated(fn (Get $get): bool => ! in_array(
                                mb_strtoupper(trim((string) ($get('name') ?? ''))),
                                ['ADMINISTRADOR', 'DELIVERY'],
                                true,
                            ))
                            ->columnSpanFull(),
                    ])
                    ->columns(1)
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => ! in_array(
                        mb_strtoupper(trim((string) ($get('name') ?? ''))),
                        ['ADMINISTRADOR', 'DELIVERY'],
                        true,
                    )),

                Section::make('Permisos de menú (experiencia iOS agrupada)')
                    ->description('El administrador decide qué módulos verá este rol. Los usuarios heredan estos permisos desde su rol.')
                    ->icon(Heroicon::SquaresPlus)
                    ->schema(self::groupedPermissionCheckboxes())
                    ->columns(1)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function hydrateGroupedPermissions(array $data): array
    {
        $allowed = $data['allowed_menu_items'] ?? User::defaultAllowedMenuItems();

        if (! is_array($allowed)) {
            $allowed = User::defaultAllowedMenuItems();
        }

        $roleName = (string) ($data['name'] ?? '');

        foreach (self::groupStatePaths() as $statePath => $group) {
            $groupKeys = array_keys(self::assignableOptionsForGroup($group, $roleName));
            $data[$statePath] = array_values(array_intersect($allowed, $groupKeys));
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    /**
     * Junta lo marcado en todos los grupos. Lo que el rol ya tenía y no se puede marcar en la
     * ficha (p. ej. permisos solo de administrador o que dependen del nombre del rol) se
     * conserva: guardar un rol nunca quita permisos que no estaban en pantalla.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $previous  permisos que el rol tenía antes de editarlo
     * @return array<string, mixed>
     */
    public static function collapseGroupedPermissions(array $data, ?array $previous = null): array
    {
        if (strtoupper((string) ($data['name'] ?? '')) === 'ADMINISTRADOR') {
            $data['allowed_menu_items'] = User::defaultAllowedMenuItems();
        } else {
            $resolved = [];
            $assignable = [];
            $roleName = (string) ($data['name'] ?? '');

            foreach (self::groupStatePaths() as $statePath => $group) {
                $assignable = [...$assignable, ...array_keys(self::assignableOptionsForGroup($group, $roleName))];
                $selected = $data[$statePath] ?? [];

                if (! is_array($selected)) {
                    continue;
                }

                $resolved = [...$resolved, ...array_map('strval', $selected)];
            }

            $kept = array_diff(array_map('strval', $previous ?? []), $assignable);

            $data['allowed_menu_items'] = array_values(array_unique([...$resolved, ...$kept]));
        }

        foreach (array_keys(self::groupStatePaths()) as $statePath) {
            unset($data[$statePath]);
        }

        return $data;
    }

    /**
     * @return array<int, Component>
     */
    private static function groupedPermissionCheckboxes(): array
    {
        $cards = [];

        foreach (self::groupStatePaths() as $statePath => $group) {
            // «General» solo tiene el inicio, que ven todos: no se muestra un grupo vacío.
            if (FarmaadminMenuAccessCatalog::optionsForGroup($group) === [] || array_diff(array_keys(FarmaadminMenuAccessCatalog::optionsForGroup($group)), self::NOT_ASSIGNABLE) === []) {
                continue;
            }

            $meta = self::GROUP_META[$group] ?? null;

            $cards[] = Section::make($group)
                ->description($meta['description'] ?? 'Permisos del grupo.')
                ->icon($meta['icon'] ?? Heroicon::SquaresPlus)
                ->schema([
                    CheckboxList::make($statePath)
                        ->label('Módulos permitidos')
                        ->options(fn (Get $get): array => self::assignableOptionsForGroup(
                            $group,
                            (string) ($get('name') ?? ''),
                        ))
                        ->columns(1)
                        ->searchable()
                        ->searchPrompt('Buscar módulo…')
                        ->noSearchResultsMessage('Ningún módulo de este grupo coincide.')
                        ->bulkToggleable()
                        ->gridDirection('row')
                        ->helperText('Marca solo los módulos que este rol puede ver en el menú.')
                        ->columnSpanFull(),
                ])
                ->columns(1)
                ->columnSpanFull();
        }

        return [
            Grid::make([
                'default' => 1,
                'xl' => 2,
            ])
                ->schema($cards),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function assignableOptionsForGroup(string $group, ?string $roleName = null): array
    {
        $options = FarmaadminMenuAccessCatalog::optionsForGroup($group);

        foreach (self::NOT_ASSIGNABLE as $key) {
            unset($options[$key]);
        }

        if (! User::roleNameMayAssignSalesVoidPermission($roleName)) {
            unset($options['sales_void']);
        }

        return $options;
    }
}
