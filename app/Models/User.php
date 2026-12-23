<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\PartnerPanelPermission;
use App\Support\Cash\CashierShiftLock;
use App\Support\Filament\FarmaadminMenuAccessCatalog;
use App\Support\Sales\PosManualDiscount;
use App\Support\Sales\SalesBillingAccess;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'branch_id', 'partner_company_id', 'partner_company_code', 'partner_user_is_active', 'partner_is_admin', 'partner_permissions', 'partner_access_sent_at', 'partner_activated_at', 'partner_last_login_at', 'partner_uses_default_password', 'roles', 'avatar_path', 'delivery_identity_document', 'delivery_mobile_phone', 'whatsapp_phone'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasAvatar
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, TwoFactorAuthenticatable;

    /**
     * Id del panel de aliados (dale · Aliados).
     */
    public const PARTNER_PANEL_ID = 'business-partners';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'cashier_shift_locked_until' => 'datetime',
            'password' => 'hashed',
            'roles' => 'array',
            'partner_user_is_active' => 'boolean',
            'partner_is_admin' => 'boolean',
            'partner_permissions' => 'array',
            'partner_access_sent_at' => 'datetime',
            'partner_activated_at' => 'datetime',
            'partner_last_login_at' => 'datetime',
            'partner_uses_default_password' => 'boolean',
        ];
    }

    /**
     * La marca de «clave estándar» de los usuarios de aliados se recalcula cada vez que cambia la clave.
     */
    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if (! $user->isPartnerCompanyUser() || ! $user->isDirty('password')) {
                return;
            }

            $default = (string) config('partner_panel.default_password');

            $user->partner_uses_default_password = $default !== '' && Hash::check($default, (string) $user->getAttributes()['password']);
        });
    }

    public function usesDefaultPartnerPassword(): bool
    {
        return $this->isPartnerCompanyUser() && (bool) $this->partner_uses_default_password;
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->take(2)
            ->map(fn ($word) => Str::substr($word, 0, 1))
            ->implode('');
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() === self::PARTNER_PANEL_ID) {
            return $this->canAccessPartnerPanel();
        }

        if ($this->isCashier() && CashierShiftLock::isLocked($this)) {
            return false;
        }

        if ($this->isPartnerCompanyUser() && ! $this->isAdministrator()) {
            return false;
        }

        return true;
    }

    /**
     * Usuario de aliado activo, cuya compañía está activa: único que entra al panel de aliados.
     */
    public function canAccessPartnerPanel(): bool
    {
        if (! $this->isPartnerCompanyUser() || ! ($this->partner_user_is_active ?? false)) {
            return false;
        }

        $company = $this->partnerCompany;

        return $company instanceof PartnerCompany && (bool) $company->is_active;
    }

    /**
     * Motivo legible por el que el usuario no puede entrar al panel de aliados, o null si puede.
     */
    public function partnerPanelAccessDeniedReason(): ?string
    {
        if (! $this->isPartnerCompanyUser()) {
            return 'Este acceso es solo para el equipo de las compañías aliadas. El personal de Farmadoc ingresa por su panel interno.';
        }

        if (! ($this->partner_user_is_active ?? false)) {
            return 'Su acceso está suspendido. Comuníquese con el administrador de su empresa o con su ejecutivo de Farmadoc.';
        }

        $company = $this->partnerCompany;

        if (! $company instanceof PartnerCompany || ! $company->is_active) {
            return 'Su empresa no está activa en este momento. Comuníquese con su ejecutivo de Farmadoc.';
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function partnerPermissionValues(): array
    {
        return PartnerPanelPermission::normalize($this->partner_permissions);
    }

    public function hasPartnerPermission(PartnerPanelPermission $permission): bool
    {
        if (! $this->isPartnerCompanyUser()) {
            return false;
        }

        if ($permission === PartnerPanelPermission::PlacePrincipalInventoryOrders && ! $this->partnerCompany?->can_place_orders) {
            return false;
        }

        if ($this->isPartnerAdmin()) {
            return true;
        }

        return in_array($permission->value, $this->partnerPermissionValues(), true);
    }

    /**
     * Administrador del panel dale · Aliados (lo designa Farmadoc): todos los permisos y gestión de usuarios.
     */
    public function isPartnerAdmin(): bool
    {
        return $this->isPartnerCompanyUser() && (bool) $this->partner_is_admin;
    }

    /**
     * Permisos efectivos (para mostrar): un administrador tiene todos.
     *
     * @return list<string>
     */
    public function effectivePartnerPermissionValues(): array
    {
        $values = $this->isPartnerAdmin() ? PartnerPanelPermission::values() : $this->partnerPermissionValues();

        if ($this->partnerCompany?->can_place_orders) {
            return $values;
        }

        return array_values(array_filter(
            $values,
            fn (string $value): bool => $value !== PartnerPanelPermission::PlacePrincipalInventoryOrders->value,
        ));
    }

    /**
     * Estado del acceso al panel de aliados: suspendido, invitación pendiente o activo.
     *
     * @return array{key: 'suspended'|'pending'|'active', label: string, color: string}
     */
    public function partnerAccessStatus(): array
    {
        if (! ($this->partner_user_is_active ?? false)) {
            return ['key' => 'suspended', 'label' => 'Suspendido', 'color' => 'danger'];
        }

        if ($this->partner_activated_at === null) {
            return ['key' => 'pending', 'label' => 'Invitación pendiente', 'color' => 'warning'];
        }

        return ['key' => 'active', 'label' => 'Activo', 'color' => 'success'];
    }

    /**
     * Si el array JSON `roles` incluye «ADMINISTRADOR», el usuario puede ver datos de todas las sucursales.
     */
    public function isAdministrator(): bool
    {
        return $this->hasRole('ADMINISTRADOR');
    }

    /**
     * Rol gerencial para gestión comercial de aliados (sin privilegios de administrador).
     */
    public function isManager(): bool
    {
        return $this->hasRole('GERENCIA') || $this->hasRole('GERENTE');
    }

    /**
     * Rol de logística: opera a nivel empresa, sin sucursal asignada ({@see BranchAuthScope}).
     */
    public function isDeliveryUser(): bool
    {
        $roles = $this->roles;
        if (! is_array($roles)) {
            return false;
        }

        return in_array('DELIVERY', $roles, true);
    }

    /**
     * Rol de caja: en listados de ventas solo debe ver las que él mismo registró ({@see Sale::created_by}).
     */
    public function isCashier(): bool
    {
        return $this->hasRole('CAJERO');
    }

    /**
     * Rol de coordinación: supervisión de ventas de la sucursal asignada, sin caja ni alta directa.
     */
    public function isCoordinator(): bool
    {
        return $this->hasRole('COORDINADORES');
    }

    /**
     * Administrador, Gerencia y Coordinadores: listado y stats de ventas, sin caja ni alta directa.
     */
    public function hasSalesBillingRestrictedRole(): bool
    {
        foreach (SalesBillingAccess::ROLES_WITHOUT_BILLING as $role) {
            if ($this->hasRole($role)) {
                return true;
            }
        }

        return false;
    }

    public function canBillSales(): bool
    {
        return ! $this->hasSalesBillingRestrictedRole();
    }

    /**
     * Foto de perfil: la cargada en el usuario o, si no hay, la del empleado de RR. HH. con el mismo correo.
     */
    public function avatarUrl(): ?string
    {
        if (filled($this->avatar_path)) {
            return Storage::disk('public')->url((string) $this->avatar_path);
        }

        $employee = $this->employeeProfile;

        return $employee instanceof Employee && $employee->hasPhoto()
            ? $employee->photoUrl()
            : null;
    }

    public function hasAvatar(): bool
    {
        return $this->avatarUrl() !== null;
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->avatarUrl();
    }

    /**
     * Ficha de empleado vinculada por correo (no hay FK entre usuarios y empleados).
     * Cargar de forma diferida: el eager loading compara correos distinguiendo mayúsculas en PHP.
     *
     * @return HasOne<Employee, $this>
     */
    public function employeeProfile(): HasOne
    {
        return $this->hasOne(Employee::class, 'email', 'email');
    }

    /**
     * Normaliza datos de formulario: usuarios con rol DELIVERY no llevan sucursal.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function stripBranchIdWhenDeliveryRole(array $data): array
    {
        $roles = $data['roles'] ?? null;
        if (is_array($roles) && in_array('DELIVERY', $roles, true)) {
            $data['branch_id'] = null;
        }

        return $data;
    }

    /**
     * Usuario vinculado a una compañía aliada (panel u operación en nombre del aliado).
     */
    public function isPartnerCompanyUser(): bool
    {
        return filled($this->partner_company_id);
    }

    /**
     * La compañía aliada del usuario tiene cupo de crédito asignado mayor que cero.
     */
    public function hasPartnerCompanyAssignedCredit(): bool
    {
        if (! $this->isPartnerCompanyUser()) {
            return false;
        }

        return PartnerCompany::query()
            ->whereKey((int) $this->partner_company_id)
            ->whereNotNull('assigned_credit_limit')
            ->where('assigned_credit_limit', '>', 0)
            ->exists();
    }

    /**
     * Etiqueta del grupo de navegación de operación por sucursal (panel Farmaadmin):
     * administradores ven «Farmadoc®»; el resto, el nombre de su sucursal.
     */
    public function navigationOperationsGroupLabel(): string
    {
        if ($this->isAdministrator() || $this->isDeliveryUser()) {
            return 'Farmadoc®';
        }

        if ($this->hasGerenciaRole()) {
            $this->loadMissing('managedBranches');
            $count = $this->managedBranches->count();
            if ($count > 1) {
                return 'Gerencia · '.$count.' sucursales';
            }
            if ($count === 1) {
                return $this->managedBranches->first()?->name ?? 'Farmadoc®';
            }
        }

        $roleBranchCount = count($this->roleBranchIds());
        if ($roleBranchCount > 1) {
            return 'Alcance · '.$roleBranchCount.' sucursales';
        }

        return $this->branch?->name ?? 'Farmadoc®';
    }

    /**
     * Rol GERENCIA: alcance operativo en varias sucursales asignadas por un administrador ({@see self::managedBranches()}).
     */
    public function hasGerenciaRole(): bool
    {
        return $this->hasRole('GERENCIA');
    }

    /**
     * Sucursales donde un usuario GERENCIA puede operar (pivote `branch_user`).
     *
     * @return BelongsToMany<Branch, $this>
     */
    public function managedBranches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_user')->withTimestamps();
    }

    /**
     * IDs de sucursales asignadas vía pivote (solo aplica con rol GERENCIA).
     *
     * @return list<int>
     */
    public function managedBranchIds(): array
    {
        if (! $this->hasGerenciaRole()) {
            return [];
        }

        $branches = $this->relationLoaded('managedBranches')
            ? $this->managedBranches
            : $this->managedBranches()->get();

        return $branches->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * IDs de sucursales heredadas desde los roles activos del usuario (pivote `branch_rol`).
     *
     * @return list<int>
     */
    public function roleBranchIds(): array
    {
        $roles = $this->roles;

        if (! is_array($roles) || $roles === []) {
            return [];
        }

        $normalized = array_values(array_unique(array_filter(array_map(
            static fn (mixed $role): string => is_string($role) ? mb_strtoupper(trim($role)) : '',
            $roles,
        ), static fn (string $role): bool => $role !== '')));

        if ($normalized === []) {
            return [];
        }

        return Rol::query()
            ->whereIn('name', $normalized)
            ->where('is_active', true)
            ->with('branches:id')
            ->get()
            ->flatMap(static fn (Rol $rol) => $rol->branches->pluck('id'))
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * IDs de sucursal para filtros de listados (no usar si {@see self::isAdministrator()} o {@see self::isDeliveryUser()}).
     *
     * Unión de: sucursales del/los roles + alcance GERENCIA (`branch_user`) o `branch_id` del usuario.
     *
     * @return list<int>
     */
    public function restrictedBranchIdsForQueries(): array
    {
        if ($this->isAdministrator() || $this->isDeliveryUser()) {
            return [];
        }

        $ids = $this->roleBranchIds();

        if ($this->hasGerenciaRole()) {
            $managed = $this->managedBranchIds();
            if ($managed !== []) {
                $ids = [...$ids, ...$managed];
            } elseif (filled($this->branch_id)) {
                $ids[] = (int) $this->branch_id;
            }
        } elseif (filled($this->branch_id)) {
            $ids[] = (int) $this->branch_id;
        }

        return array_values(array_unique(array_filter(
            $ids,
            static fn (int $id): bool => $id > 0,
        )));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    public static function extractGerenciaManagedBranchIdsFromData(array $data): array
    {
        $roles = $data['roles'] ?? null;
        if (! is_array($roles)) {
            return [];
        }

        $normalized = array_map(
            static fn (mixed $r): string => is_string($r) ? strtoupper(trim($r)) : '',
            $roles,
        );

        if (! in_array('GERENCIA', $normalized, true)) {
            return [];
        }

        $raw = $data['managed_branch_ids'] ?? null;
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): int => (int) $id,
            $raw,
        ))));
    }

    /**
     * Quita del payload campos que no son columnas y fija `branch_id` principal para usuarios GERENCIA.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeGerenciaBranchFields(array $data): array
    {
        $ids = self::extractGerenciaManagedBranchIdsFromData($data);
        unset($data['managed_branch_ids']);

        $roles = $data['roles'] ?? null;
        if (is_array($roles)) {
            $normalized = array_map(
                static fn (mixed $r): string => is_string($r) ? strtoupper(trim($r)) : '',
                $roles,
            );
            if (in_array('GERENCIA', $normalized, true) && $ids !== []) {
                sort($ids);
                $data['branch_id'] = $ids[0];
            }
        }

        return $data;
    }

    /**
     * Acceso al módulo de Marketing (panel Farmaadmin): administradores o rol MARKETING.
     */
    public function canAccessMarketingModule(): bool
    {
        if ($this->isAdministrator()) {
            return true;
        }

        $roles = $this->roles;
        if (! is_array($roles)) {
            return false;
        }

        return in_array('MARKETING', $roles, true);
    }

    /**
     * Acceso completo al módulo RRHH (empleados, asignaciones, deducciones, nómina).
     */
    public function canAccessHrModule(): bool
    {
        return $this->isAdministrator();
    }

    /**
     * Crear y consultar solicitudes de personal: administrador o rol con el permiso del menú.
     */
    public function canAccessRecruitmentRequests(): bool
    {
        return $this->isAdministrator() || $this->canAccessFarmaadminMenuKey('hr_recruitment_requests');
    }

    /**
     * Banco de candidatos y sus CV, que contienen datos personales.
     */
    public function canAccessRecruitmentCandidates(): bool
    {
        return $this->isAdministrator()
            || $this->canAccessFarmaadminMenuKey('hr_recruitment_candidates')
            || $this->canAccessFarmaadminMenuKey('hr_recruitment_selection');
    }

    /**
     * Tablero del proceso de selección.
     */
    public function canAccessRecruitmentSelection(): bool
    {
        return $this->isAdministrator() || $this->canAccessFarmaadminMenuKey('hr_recruitment_selection');
    }

    /**
     * Crear cursos y programar capacitaciones es exclusivo del administrador.
     */
    public function canManageTraining(): bool
    {
        return $this->isAdministrator();
    }

    /**
     * Ver capacitaciones de sus sucursales.
     */
    public function canAccessTrainingSessions(): bool
    {
        return $this->isAdministrator() || $this->canAccessFarmaadminMenuKey('hr_training_sessions');
    }

    /**
     * Marcar asistencia y registrar resultados.
     */
    public function canAccessTrainingRecords(): bool
    {
        return $this->isAdministrator() || $this->canAccessFarmaadminMenuKey('hr_training_records');
    }

    /**
     * Iniciar egresos. El registro no muestra montos.
     */
    public function canAccessEmployeeExits(): bool
    {
        return $this->isAdministrator() || $this->canAccessFarmaadminMenuKey('hr_exits');
    }

    /**
     * Preparar liquidaciones. Aprobar y pagar es solo del administrador.
     */
    public function canAccessEmployeeSettlements(): bool
    {
        return $this->isAdministrator() || $this->canAccessFarmaadminMenuKey('hr_settlements');
    }

    /**
     * @return HasMany<AiAgentConversation, $this>
     */
    public function aiAgentConversations(): HasMany
    {
        return $this->hasMany(AiAgentConversation::class);
    }

    /**
     * Crear/ver préstamos RRHH: administrador o gerencia.
     */
    public function canManageHrLoans(): bool
    {
        return $this->isAdministrator() || $this->hasGerenciaRole();
    }

    /**
     * Solicitar, aprobar o gastar caja chica: administrador o gerencia.
     */
    public function canManagePettyCash(): bool
    {
        return $this->isAdministrator() || $this->isManager();
    }

    /**
     * Acceso por ítem de menú del panel Farmaadmin según los roles activos del usuario.
     */
    public function canAccessFarmaadminMenuKey(string $menuKey): bool
    {
        $allowed = $this->resolvedAllowedFarmaadminMenuItems();

        if (in_array($menuKey, $allowed, true)) {
            return true;
        }

        // Quien usa la caja (menú «Ventas») ve también sus ventas por convenio: llega a la nota de entrega al cerrar la venta.
        // Retenciones IVA (clientes) se controlaba por error con «Ventas»: quien tiene Ventas la conserva, y
        // ahora también se puede dar sola con su propio permiso.
        // Quien atiende la bandeja de WhatsApp ve los expedientes de sus clientes (no tiene que pedirlos otra vez).
        if ($menuKey === 'whatsapp_customer_records' && in_array('whatsapp_inbox', $allowed, true)) {
            return true;
        }

        return in_array($menuKey, ['partner_agreement_sales', 'sales_vat_retentions'], true) && in_array('sales', $allowed, true);
    }

    /**
     * Descuento porcentual sobre el total de la venta en caja.
     */
    public function canApplyPosSaleDiscount(): bool
    {
        return $this->canAccessFarmaadminMenuKey(PosManualDiscount::SALE_PERMISSION);
    }

    /**
     * Descuento porcentual por producto en la caja.
     */
    public function canApplyPosLineDiscount(): bool
    {
        return $this->canAccessFarmaadminMenuKey(PosManualDiscount::LINE_PERMISSION);
    }

    /**
     * Ver la columna «Precio directo» en el listado de productos.
     */
    public function canSeeProductDirectPrice(): bool
    {
        if ($this->isAdministrator()) {
            return true;
        }

        return $this->canAccessFarmaadminMenuKey('product_direct_price');
    }

    /**
     * Editar el precio directo en el listado de productos (solo administrador).
     */
    public function canEditProductDirectPrice(): bool
    {
        return $this->isAdministrator();
    }

    /**
     * Ver el precio especial por sucursal: administradores, gerentes y quien tenga el permiso asignado en su rol.
     */
    public function canSeeBranchSpecialPrice(): bool
    {
        return $this->isAdministrator()
            || $this->isManager()
            || $this->hasExplicitFarmaadminPermission('inventory_branch_special_price');
    }

    /**
     * Asignar o quitar el precio especial por sucursal: administradores y roles a los que el administrador
     * les marcó el permiso (p. ej. CAJERO). Los roles con acceso total implícito no lo heredan.
     */
    public function canEditBranchSpecialPrice(): bool
    {
        return $this->isAdministrator()
            || $this->hasExplicitFarmaadminPermission('inventory_branch_special_price');
    }

    /**
     * El permiso está marcado explícitamente en algún rol activo del usuario
     * (no cuenta el acceso total de los roles sin lista de permisos).
     */
    public function hasExplicitFarmaadminPermission(string $menuKey): bool
    {
        $roles = $this->roles;

        if (! is_array($roles) || $roles === []) {
            return false;
        }

        return Rol::query()
            ->whereIn('name', $roles)
            ->where('is_active', true)
            ->get(['allowed_menu_items'])
            ->contains(fn (Rol $rol): bool => is_array($rol->allowed_menu_items)
                && in_array($menuKey, $rol->allowed_menu_items, true));
    }

    /**
     * Puede marcar «Usar OTP» en los modales que piden clave: usa la OTP que solicitó sin
     * esperar a un gerente o administrador. Queda registrado en `otp_codes` y se avisa a los administradores.
     */
    public function canSelfApplyOtp(): bool
    {
        return $this->canAccessFarmaadminMenuKey('otp_self_apply');
    }

    /**
     * Anular ventas completadas: solo Administrador o Gerencia, con permiso asignado al rol.
     */
    public function canVoidSales(): bool
    {
        if (! $this->hasSalesVoidEligibleRole()) {
            return false;
        }

        return $this->canAccessFarmaadminMenuKey('sales_void');
    }

    /**
     * Roles que pueden recibir el permiso «Anular ventas» en la ficha de rol.
     */
    public function hasSalesVoidEligibleRole(): bool
    {
        return $this->isAdministrator() || $this->hasGerenciaRole() || $this->hasRole('GERENTE');
    }

    /**
     * Si el permiso «Anular ventas» puede mostrarse al configurar un rol en el catálogo.
     */
    public static function roleNameMayAssignSalesVoidPermission(?string $roleName): bool
    {
        $normalized = mb_strtoupper(trim((string) $roleName));

        return in_array($normalized, ['ADMINISTRADOR', 'GERENCIA', 'GERENTE'], true);
    }

    /**
     * Permisos de menú ya resueltos de esta instancia: se consultan muchas veces por petición (cada botón de
     * la bandeja) y los roles no cambian dentro de una petición.
     *
     * @var list<string>|null
     */
    private ?array $resolvedMenuItemsMemo = null;

    /**
     * @return list<string>
     */
    public function resolvedAllowedFarmaadminMenuItems(): array
    {
        return $this->resolvedMenuItemsMemo ??= $this->resolveAllowedFarmaadminMenuItems();
    }

    /**
     * @return list<string>
     */
    private function resolveAllowedFarmaadminMenuItems(): array
    {
        if ($this->isAdministrator()) {
            return FarmaadminMenuAccessCatalog::allKeys();
        }

        $roles = $this->roles;

        if (! is_array($roles) || $roles === []) {
            return [];
        }

        $resolved = [];
        $allKeys = FarmaadminMenuAccessCatalog::allKeys();

        $records = Rol::query()
            ->whereIn('name', $roles)
            ->where('is_active', true)
            ->get(['allowed_menu_items']);

        foreach ($records as $record) {
            if ($record->allowed_menu_items === null) {
                return $allKeys;
            }

            if (! is_array($record->allowed_menu_items)) {
                continue;
            }

            $resolved = [...$resolved, ...$record->allowed_menu_items];
        }

        return array_values(array_unique($resolved));
    }

    /**
     * Opciones por defecto para alta/edición de roles.
     *
     * @return list<string>
     */
    public static function defaultAllowedMenuItems(): array
    {
        return FarmaadminMenuAccessCatalog::allKeys();
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<PartnerCompany, $this>
     */
    public function partnerCompany(): BelongsTo
    {
        return $this->belongsTo(PartnerCompany::class);
    }

    /**
     * Vinculación en `partner_company_users` (si existe).
     *
     * @return HasOne<PartnerCompanyUser, $this>
     */
    public function partnerCompanyUserLink(): HasOne
    {
        return $this->hasOne(PartnerCompanyUser::class);
    }

    /**
     * Caja física (efectivo para vueltos). Un cajero tiene como máximo un registro.
     *
     * @return HasOne<PhysicalCashBox, $this>
     */
    public function physicalCashBox(): HasOne
    {
        return $this->hasOne(PhysicalCashBox::class);
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Rol::class);
    }

    protected function hasRole(string $role): bool
    {
        $roles = $this->getAttributeValue('roles');

        if (is_string($roles)) {
            $decoded = json_decode($roles, true);
            $roles = is_array($decoded) ? $decoded : [$roles];
        }

        if ($roles instanceof Collection) {
            $roles = $roles->all();
        }

        if (! is_array($roles)) {
            return false;
        }

        $normalizedRole = strtoupper(trim($role));
        $normalizedRoles = array_map(
            fn (mixed $item): string => is_string($item) ? strtoupper(trim($item)) : '',
            $roles
        );

        return in_array($normalizedRole, $normalizedRoles, true);
    }
}
