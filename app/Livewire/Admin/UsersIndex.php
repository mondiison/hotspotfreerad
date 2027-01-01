<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\SortsTable;
use App\Models\User;
use App\Services\SecurityActivityService;
use App\Services\UserManagementService;
use App\Support\StaffPermissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class UsersIndex extends Component
{
    use SortsTable, WithPagination;

    public string $search = '';

    public string $role = '';

    public string $status = '';

    public string $passkey_status = '';

    public string $sortBy = 'created_at';

    public string $sortDirection = 'desc';

    public bool $showFormModal = false;

    public bool $showDeleteModal = false;

    public ?int $editingUserId = null;

    public ?int $deletingUserId = null;

    public string $tenant_id = '';

    public string $name = '';

    public string $email = '';

    public string $user_role = 'tenant_admin';

    public array $user_permissions = [];

    public string $user_shop_id = '';

    public string $password = '';

    public bool $is_active = true;

    public ?string $savedMessage = null;

    protected $queryString = [
        'search' => ['except' => ''],
        'role' => ['except' => ''],
        'status' => ['except' => ''],
        'passkey_status' => ['except' => ''],
        'sortBy' => ['except' => 'created_at'],
        'sortDirection' => ['except' => 'desc'],
    ];

    public function mount(array $filters = []): void
    {
        $this->search = (string) ($filters['search'] ?? '');
        $this->role = (string) ($filters['role'] ?? '');
        $this->status = (string) ($filters['status'] ?? '');
        $this->passkey_status = (string) ($filters['passkey_status'] ?? '');
    }

    public function updated($property): void
    {
        if (in_array($property, ['search', 'role', 'status', 'passkey_status'], true)) {
            $this->resetPage();
        }
    }

    public function create(): void
    {
        $this->resetForm();
        $this->tenant_id = (string) (auth()->user()->isSuperAdmin() ? '' : auth()->user()->tenant_id);
        $this->user_role = 'tenant_admin';
        $this->showFormModal = true;
    }

    public function edit(int $userId, UserManagementService $users): void
    {
        $managedUser = User::findOrFail($userId);
        $users->assertCanManage(auth()->user(), $managedUser);

        $this->editingUserId = $managedUser->id;
        $this->tenant_id = (string) $managedUser->tenant_id;
        $this->name = (string) $managedUser->name;
        $this->email = (string) $managedUser->email;
        $this->user_role = (string) $managedUser->role;
        $this->user_permissions = $managedUser->permissions ?? [];
        $this->user_shop_id = (string) ($managedUser->shop_id ?? '');
        $this->password = '';
        $this->is_active = (bool) $managedUser->is_active;
        $this->savedMessage = null;
        $this->showFormModal = true;
    }

    public function save(UserManagementService $users): void
    {
        $actor = auth()->user();
        $managedUser = $this->editingUserId ? User::findOrFail($this->editingUserId) : null;

        $data = Validator::make([
            'tenant_id' => $this->tenant_id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->user_role,
            'permissions' => $this->user_permissions,
            'shop_id' => $this->user_shop_id ?: null,
            'password' => $this->password,
            'is_active' => $this->is_active,
        ], $users->rules($actor, $managedUser))->validate();

        if ($managedUser) {
            $users->update($managedUser, $data, $actor);
            $this->savedMessage = __('User updated.');
        } else {
            $users->create($data, $actor);
            $this->savedMessage = __('User created.');
        }

        $this->showFormModal = false;
        $this->resetForm();
        $this->resetPage();
    }

    public function confirmDelete(int $userId, UserManagementService $users): void
    {
        $managedUser = User::findOrFail($userId);
        $users->assertCanManage(auth()->user(), $managedUser);

        $this->deletingUserId = $managedUser->id;
        $this->showDeleteModal = true;
    }

    public function sendPasswordResetLink(int $userId, UserManagementService $users, SecurityActivityService $activity): void
    {
        $managedUser = User::findOrFail($userId);
        $users->assertCanManage(auth()->user(), $managedUser);

        // Confirmed live 2026-12-12: a bad SMTP credential makes
        // Password::sendResetLink() throw a genuine TransportException
        // rather than returning a status string -- uncaught, this
        // crashed the whole Livewire request with a raw 500 instead of
        // this component's own established "addError(), stay on the
        // page" pattern for the ordinary failure case right below.
        try {
            $status = Password::sendResetLink([
                'email' => $managedUser->email,
            ]);
        } catch (TransportExceptionInterface $exception) {
            Log::error('Managed user password reset link could not be sent (mail transport failure).', [
                'managed_user_id' => $managedUser->id,
                'managed_user_email' => $managedUser->email,
                'exception' => $exception->getMessage(),
            ]);
            $this->addError('user', __('Could not send the reset email right now -- please try again shortly.'));

            return;
        }

        if ($status !== Password::RESET_LINK_SENT) {
            $this->addError('user', __('Unable to send a password reset link right now.'));

            return;
        }

        $this->savedMessage = __('Password reset link sent to :email.', ['email' => $managedUser->email]);

        $activity->log(auth()->user(), 'managed_user_password_reset_sent', 'Password reset link sent to managed user.', [
            'managed_user_id' => $managedUser->id,
            'managed_user_email' => $managedUser->email,
        ]);
    }

    public function delete(UserManagementService $users): void
    {
        if (! $this->deletingUserId) {
            return;
        }

        try {
            $users->delete(User::findOrFail($this->deletingUserId), auth()->user());
        } catch (ValidationException $exception) {
            $this->showDeleteModal = false;
            $this->addError('user', $exception->errors()['user'][0] ?? 'Unable to delete this user.');

            return;
        }

        $this->showDeleteModal = false;
        $this->deletingUserId = null;
        $this->savedMessage = __('User deleted.');
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'role', 'status', 'passkey_status']);
        $this->resetPage();
    }

    protected function sortableColumns(): array
    {
        return ['created_at', 'name', 'email'];
    }

    public function render(UserManagementService $users)
    {
        $this->validateOnlyFilters();

        $actor = auth()->user();

        $adminUsers = User::query()
            ->with(['tenant', 'shop'])
            ->withCount('passkeys')
            ->when(! $actor->isSuperAdmin(), fn ($query) => $query->where('tenant_id', $actor->tenant_id))
            ->when($this->search, function ($query): void {
                $query->where(function ($query): void {
                    $query
                        ->where('name', 'like', "%{$this->search}%")
                        ->orWhere('email', 'like', "%{$this->search}%")
                        ->orWhereHas('tenant', fn ($tenant) => $tenant->where('company_name', 'like', "%{$this->search}%"));
                });
            })
            ->when($this->role, fn ($query) => $query->where('role', $this->role))
            ->when($this->status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($this->status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when($this->passkey_status === 'registered', fn ($query) => $query->has('passkeys'))
            ->when($this->passkey_status === 'missing', fn ($query) => $query->doesntHave('passkeys'))
            ->orderBy($this->sortBy, $this->sortDirection)
            ->paginate(15);

        return view('livewire.admin.users-index', [
            'users' => $adminUsers,
            'tenants' => $this->tenants($users),
            'deletingUser' => $this->deletingUserId ? User::find($this->deletingUserId) : null,
            'permissionOptions' => StaffPermissions::catalog(),
            'shopOptions' => $users->shopOptions($this->tenant_id !== '' ? (int) $this->tenant_id : null),
        ]);
    }

    private function tenants(UserManagementService $users): Collection
    {
        return $users->tenantOptions(auth()->user());
    }

    private function resetForm(): void
    {
        $this->reset([
            'editingUserId',
            'tenant_id',
            'name',
            'email',
            'password',
            'user_permissions',
            'user_shop_id',
        ]);
        $this->user_role = 'tenant_admin';
        $this->is_active = true;
        $this->resetValidation();
    }

    private function validateOnlyFilters(): void
    {
        validator([
            'role' => $this->role ?: null,
            'status' => $this->status ?: null,
            'passkey_status' => $this->passkey_status ?: null,
        ], [
            'role' => ['nullable', Rule::in(['super_admin', 'tenant_admin', 'tenant_staff'])],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'passkey_status' => ['nullable', Rule::in(['registered', 'missing'])],
        ])->validate();
    }
}
