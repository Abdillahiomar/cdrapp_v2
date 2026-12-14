<?php

use App\Models\User;
use App\Models\Agency;
use App\Models\AuditLog;
use App\Models\Department;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new class extends Component {

    use WithPagination;

    public string $search       = '';
    public string $filterRole   = '';
    public string $filterStatus = '';   // '' | active | inactive

    // Modal modification
    public bool   $showEditModal = false;
    public ?int   $editUserId    = null;
    public string $editName      = '';
    public string $editEmail     = '';
    public string $editPhone     = '';
    public string $editMatricule = '';
    public string $editJobTitle  = '';
    public bool   $editActive    = true;
    public string $selectedRole  = '';
    // Non typés : un <select> « Aucun » renvoie une chaîne vide, convertie en null à l'enregistrement
    public $selectedDept   = null;
    public $selectedAgency = null;

    // Réinitialisation du mot de passe (saisi par l'administrateur, non imposé à changer)
    public string $resetPassword        = '';
    public string $resetPasswordConfirm = '';
    public bool   $passwordResetDone    = false;

    // Modal création utilisateur
    public bool   $showCreateModal = false;
    public string $newName         = '';
    public string $newEmail        = '';
    public string $newPhone        = '';
    public string $newMatricule    = '';
    public string $newJobTitle     = '';
    public string $newPassword     = '';
    public string $newRole         = '';
    public $newDept         = null;
    public $newAgency       = null;

    public function updated($property): void
    {
        if (in_array($property, ['search', 'filterRole', 'filterStatus'], true)) {
            $this->resetPage();
        }
    }

    private function authorizeAction(string $permission): void
    {
        abort_unless(auth()->user()?->can($permission), 403);
    }

    /** Ferme toutes les sessions ouvertes de l'utilisateur (sessions stockées en base) */
    private function closeSessions(User $user): void
    {
        $user->setRememberToken(Str::random(60));
        $user->saveQuietly();

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->delete();
        }
    }

    /** Nombre de super-admins actifs (pour ne jamais retirer le dernier) */
    private function activeSuperAdmins(): int
    {
        return User::role('super-admin')->where('is_active', true)->count();
    }

    private static function blank(?string $v): ?string
    {
        $v = trim((string) $v);
        return $v === '' ? null : $v;
    }

    // ─── Modification ───────────────────────────────────────────

    public function ouvrirEdition(int $userId): void
    {
        $this->authorizeAction('admin.users.edit');

        $user = User::with('roles')->findOrFail($userId);
        $this->resetErrorBag();
        $this->editUserId     = $userId;
        $this->editName       = $user->name;
        $this->editEmail      = $user->email;
        $this->editPhone      = (string) $user->phone;
        $this->editMatricule  = (string) $user->matricule;
        $this->editJobTitle   = (string) $user->job_title;
        $this->editActive     = $user->isActive();
        $this->selectedRole   = $user->roles->first()?->name ?? '';
        $this->selectedDept   = $user->department_id;
        $this->selectedAgency = $user->agency_id;
        $this->resetPassword        = '';
        $this->resetPasswordConfirm = '';
        $this->passwordResetDone    = false;
        $this->showEditModal  = true;
    }

    public function sauvegarder(): void
    {
        $this->authorizeAction('admin.users.edit');

        $user = User::with('roles', 'department', 'agency')->findOrFail($this->editUserId);
        $self = $user->id === auth()->id();

        $this->validate([
            'editName'       => 'required|string|min:2|max:100',
            'editEmail'      => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'editPhone'      => ['nullable', 'string', 'max:30', 'regex:/^[0-9 +().\-]{6,30}$/'],
            'editMatricule'  => ['nullable', 'string', 'max:50', Rule::unique('users', 'matricule')->ignore($user->id)],
            'editJobTitle'   => 'nullable|string|max:100',
            'selectedRole'   => 'required|string|exists:roles,name',
            'selectedDept'   => 'nullable|exists:departments,id',
            'selectedAgency' => 'nullable|exists:agencies,id',
        ], [
            'editName.required'   => 'Le nom est obligatoire.',
            'editEmail.required'  => 'L\'email est obligatoire.',
            'editEmail.email'     => 'L\'email n\'est pas valide.',
            'editEmail.unique'    => 'Cet email est déjà utilisé.',
            'editPhone.regex'     => 'Le téléphone ne doit contenir que des chiffres, espaces et + ( ) - .',
            'editMatricule.unique'=> 'Ce matricule est déjà utilisé.',
            'selectedRole.required' => 'Le rôle est obligatoire.',
        ]);

        $oldRole = $user->roles->first()?->name;

        // Garde-fous : pas sur soi-même, et jamais le dernier super-admin actif
        if ($self && ($this->selectedRole !== $oldRole || ! $this->editActive)) {
            $this->addError('selectedRole', 'Vous ne pouvez pas changer votre propre rôle ni désactiver votre propre compte.');
            return;
        }
        if ($oldRole === 'super-admin' && $user->isActive()
            && ($this->selectedRole !== 'super-admin' || ! $this->editActive)
            && $this->activeSuperAdmins() <= 1) {
            $this->addError('selectedRole', 'C\'est le dernier super-admin actif : il ne peut pas perdre ce rôle ni être désactivé.');
            return;
        }

        $new = [
            'name'          => trim($this->editName),
            'email'         => Str::lower(trim($this->editEmail)),
            'phone'         => self::blank($this->editPhone),
            'matricule'     => self::blank($this->editMatricule),
            'job_title'     => self::blank($this->editJobTitle),
            'department_id' => $this->selectedDept ?: null,
            'agency_id'     => $this->selectedAgency ?: null,
        ];

        // Détail des changements pour le journal (ancienne → nouvelle valeur)
        $labels = ['name' => 'Nom', 'email' => 'Email', 'phone' => 'Téléphone', 'matricule' => 'Matricule', 'job_title' => 'Poste'];
        $changes = [];
        foreach ($labels as $field => $label) {
            if ((string) $user->$field !== (string) $new[$field]) {
                $changes[] = $label . ' : ' . ($user->$field ?: '—') . ' → ' . ($new[$field] ?: '—');
            }
        }
        if ((int) $user->department_id !== (int) $new['department_id']) {
            $changes[] = 'Département : ' . ($user->department?->name ?: '—') . ' → ' . (Department::find($new['department_id'])?->name ?: '—');
        }
        if ((int) $user->agency_id !== (int) $new['agency_id']) {
            $changes[] = 'Agence : ' . ($user->agency?->label() ?: '—') . ' → ' . (Agency::find($new['agency_id'])?->label() ?: '—');
        }
        if ($oldRole !== $this->selectedRole) {
            $changes[] = 'Rôle : ' . ($oldRole ?: '—') . ' → ' . $this->selectedRole;
        }

        $wasActive = $user->isActive();

        DB::transaction(function () use ($user, $new) {
            $user->update($new + ['is_active' => $this->editActive]);
            $user->syncRoles([$this->selectedRole]);
        });

        if ($changes) {
            AuditLog::admin('user.updated', $user, implode(' ; ', $changes));
        }
        if ($wasActive !== $this->editActive) {
            AuditLog::admin($this->editActive ? 'user.activated' : 'user.deactivated', $user);
            if (! $this->editActive) {
                $this->closeSessions($user);
            }
        }

        $this->showEditModal = false;
        session()->flash('success', "Utilisateur {$user->name} mis à jour.");
    }

    public function reinitialiserMotDePasse(): void
    {
        $this->authorizeAction('admin.users.edit');

        $user = User::findOrFail($this->editUserId);
        if ($user->id === auth()->id()) {
            $this->addError('resetPassword', 'Pour votre propre mot de passe, passez par « Mon profil ».');
            return;
        }

        $this->validate([
            'resetPassword'        => 'required|string|min:8|max:100',
            'resetPasswordConfirm' => 'required|same:resetPassword',
        ], [
            'resetPassword.required'        => 'Saisissez le mot de passe temporaire.',
            'resetPassword.min'             => 'Le mot de passe doit contenir au moins 8 caractères.',
            'resetPasswordConfirm.required' => 'Confirmez le mot de passe.',
            'resetPasswordConfirm.same'     => 'Les deux mots de passe ne correspondent pas.',
        ]);

        $user->update(['password' => Hash::make($this->resetPassword)]);
        $this->closeSessions($user);
        AuditLog::admin('user.password_reset', $user);

        $this->resetPassword        = '';
        $this->resetPasswordConfirm = '';
        $this->passwordResetDone    = true;
    }

    public function fermerModal(): void
    {
        $this->showEditModal = false;
        $this->editUserId    = null;
        $this->resetErrorBag();
        $this->reset(['resetPassword', 'resetPasswordConfirm', 'passwordResetDone']);
    }

    // ─── Création ───────────────────────────────────────────────

    public function ouvrirCreation(): void
    {
        $this->authorizeAction('admin.users.create');

        $this->resetErrorBag();
        $this->reset(['newName', 'newEmail', 'newPhone', 'newMatricule', 'newJobTitle', 'newPassword', 'newRole', 'newDept', 'newAgency']);
        $this->showCreateModal = true;
    }

    public function creerUtilisateur(): void
    {
        $this->authorizeAction('admin.users.create');

        $this->validate([
            'newName'      => 'required|string|min:2|max:100',
            'newEmail'     => 'required|email|max:255|unique:users,email',
            'newPhone'     => ['nullable', 'string', 'max:30', 'regex:/^[0-9 +().\-]{6,30}$/'],
            'newMatricule' => 'nullable|string|max:50|unique:users,matricule',
            'newJobTitle'  => 'nullable|string|max:100',
            'newPassword'  => 'required|string|min:8',
            'newRole'      => 'required|string|exists:roles,name',
            'newDept'      => 'nullable|exists:departments,id',
            'newAgency'    => 'nullable|exists:agencies,id',
        ], [
            'newName.required'     => 'Le nom est obligatoire.',
            'newEmail.required'    => 'L\'email est obligatoire.',
            'newEmail.unique'      => 'Cet email est déjà utilisé.',
            'newPhone.regex'       => 'Le téléphone ne doit contenir que des chiffres, espaces et + ( ) - .',
            'newMatricule.unique'  => 'Ce matricule est déjà utilisé.',
            'newPassword.required' => 'Le mot de passe est obligatoire.',
            'newPassword.min'      => 'Le mot de passe doit contenir au moins 8 caractères.',
            'newRole.required'     => 'Le rôle est obligatoire.',
        ]);

        $user = DB::transaction(function () {
            $user = User::create([
                'name'          => trim($this->newName),
                'email'         => Str::lower(trim($this->newEmail)),
                'phone'         => self::blank($this->newPhone),
                'matricule'     => self::blank($this->newMatricule),
                'job_title'     => self::blank($this->newJobTitle),
                'password'      => Hash::make($this->newPassword),
                'department_id' => $this->newDept ?: null,
                'agency_id'     => $this->newAgency ?: null,
            ]);
            $user->assignRole($this->newRole);

            return $user;
        });

        AuditLog::admin('user.created', $user, 'Rôle : ' . $this->newRole);

        $this->showCreateModal = false;
        $this->reset(['newPassword']);
        session()->flash('success', "Utilisateur {$user->name} créé avec succès.");
    }

    public function fermerCreateModal(): void
    {
        $this->showCreateModal = false;
        $this->resetErrorBag();
        $this->reset(['newName', 'newEmail', 'newPhone', 'newMatricule', 'newJobTitle', 'newPassword', 'newRole', 'newDept', 'newAgency']);
    }

    public function with(): array
    {
        $roleClass = config('permission.models.role');

        $query = User::with('roles', 'department', 'agency');

        if ($this->search) {
            $term = '%' . $this->search . '%';
            $query->where(function ($q) use ($term) {
                $q->whereLike('name', $term)
                  ->orWhereLike('email', $term)
                  ->orWhereLike('phone', $term)
                  ->orWhereLike('matricule', $term);
            });
        }

        if ($this->filterRole) {
            $query->whereHas('roles', fn ($q) => $q->where('name', $this->filterRole));
        }

        if ($this->filterStatus !== '') {
            $query->where('is_active', $this->filterStatus === 'active');
        }

        return [
            'users'       => $query->orderByDesc('is_active')->orderBy('name')->paginate(50),
            'roles'       => $roleClass::withCount('permissions')->orderBy('name')->get(),
            'departments' => Department::orderBy('name')->get(),
            // Agences actives, plus celle de l'utilisateur modifié si elle a été désactivée
            'agencies'    => Agency::where('is_active', true)
                ->when($this->selectedAgency, fn ($q) => $q->orWhere('id', $this->selectedAgency))
                ->orderBy('code')
                ->get(),
            'canEdit'     => auth()->user()->can('admin.users.edit'),
            'canCreate'   => auth()->user()->can('admin.users.create'),
            'editingSelf' => $this->editUserId === auth()->id(),
        ];
    }
};
?>


<div style="padding:24px;">
    @php
        $inp   = 'width:100%; box-sizing:border-box; border:1px solid #d1d5db; border-radius:7px; padding:9px 12px; font-size:13px; color:#111827; outline:none; background:#fff;';
        $lbl   = 'font-size:11px; color:#6b7280; display:block; margin-bottom:4px; font-weight:600;';
        $err   = 'font-size:10px; color:#E24B4A; margin:4px 0 0;';
        $sect  = 'font-size:11px; font-weight:700; color:#1B2F6E; text-transform:uppercase; letter-spacing:.04em; margin:0 0 10px;';
        $roleColors = [
            'super-admin'         => ['bg'=>'#FDECEA','color'=>'#7F1D1D','border'=>'#f5a8a8'],
            'directeur'           => ['bg'=>'#E8ECF8','color'=>'#1B2F6E','border'=>'#a8b8e8'],
            'analyste-finance'    => ['bg'=>'#E5F5ED','color'=>'#005C2B','border'=>'#a7d7b8'],
            'analyste-conformite' => ['bg'=>'#FFF3D0','color'=>'#7A4F00','border'=>'#f5d98a'],
            'agent-operations'    => ['bg'=>'#F3E8FF','color'=>'#6B21A8','border'=>'#d4a8f0'],
            'auditeur'            => ['bg'=>'#f3f4f6','color'=>'#374151','border'=>'#d1d5db'],
        ];
        $defaultRc = ['bg'=>'#f3f4f6','color'=>'#374151','border'=>'#d1d5db'];
    @endphp

    {{-- FLASH --}}
    @if(session('success'))
        <div style="background:#E5F5ED; color:#005C2B; border:1px solid #a7d7b8; border-radius:8px; padding:12px 16px; margin-bottom:16px; font-size:13px; display:flex; align-items:center; gap:8px;">
            <svg width="14" height="14" viewBox="0 0 16 16" fill="none">
                <path d="M3 8l3.5 3.5L13 5" stroke="#16a34a" stroke-width="1.5" stroke-linecap="round"/>
            </svg>
            {{ session('success') }}
        </div>
    @endif

    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:20px; gap:12px; flex-wrap:wrap;">
        <div>
            <h2 style="font-size:16px; font-weight:700; color:#111827; margin:0 0 4px;">Gestion des utilisateurs</h2>
            <p style="font-size:12px; color:#9ca3af; margin:0;">Informations, rôle, département, agence, mot de passe et activation de chaque compte.</p>
        </div>
        @if($canCreate)
            <button wire:click="ouvrirCreation"
                    style="background:#1B2F6E; color:#fff; font-size:13px; font-weight:600; padding:9px 18px; border-radius:8px; border:none; cursor:pointer; display:flex; align-items:center; gap:7px;">
                <svg width="14" height="14" viewBox="0 0 16 16" fill="none">
                    <path d="M8 2v12M2 8h12" stroke="white" stroke-width="1.8" stroke-linecap="round"/>
                </svg>
                Nouvel utilisateur
            </button>
        @endif
    </div>

    {{-- FILTRES --}}
    <div style="background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:16px; margin-bottom:16px; display:flex; gap:12px; flex-wrap:wrap; align-items:flex-end;">
        <div>
            <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Rechercher</label>
            <input type="text" wire:model.live.debounce.400ms="search"
                   placeholder="Nom, email, téléphone, matricule..."
                   style="border:1px solid #d1d5db; border-radius:7px; padding:8px 12px; font-size:13px; color:#111827; outline:none; width:260px;">
        </div>
        <div>
            <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Filtrer par rôle</label>
            <select wire:model.live="filterRole"
                    style="border:1px solid #d1d5db; border-radius:7px; padding:8px 12px; font-size:13px; color:#111827; outline:none; background:#fff; width:200px;">
                <option value="">Tous les rôles</option>
                @foreach($roles as $role)
                    <option value="{{ $role->name }}">{{ $role->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Statut</label>
            <select wire:model.live="filterStatus"
                    style="border:1px solid #d1d5db; border-radius:7px; padding:8px 12px; font-size:13px; color:#111827; outline:none; background:#fff; width:150px;">
                <option value="">Tous</option>
                <option value="active">Actifs</option>
                <option value="inactive">Désactivés</option>
            </select>
        </div>
    </div>

    {{-- TABLEAU --}}
    <div style="background:#fff; border:1px solid #e5e7eb; border-radius:10px; overflow:hidden;">

        <div style="padding:12px 16px; border-bottom:1px solid #e5e7eb; display:flex; align-items:center; justify-content:space-between;">
            <p style="font-size:13px; font-weight:600; color:#111827; margin:0;">Utilisateurs</p>
            <span style="background:#E8ECF8; color:#1B2F6E; font-size:11px; font-weight:600; padding:3px 10px; border-radius:20px;">
                {{ $users->total() }} utilisateur(s)
            </span>
        </div>

        <div style="overflow-x:auto;">
            <table style="width:100%; border-collapse:collapse; font-size:12px;">
                <thead>
                    <tr style="background:#F7F8FC;">
                        <th style="padding:10px 16px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb;">#</th>
                        <th style="padding:10px 16px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb;">Utilisateur</th>
                        <th style="padding:10px 16px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb;">Téléphone / Matricule</th>
                        <th style="padding:10px 16px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb;">Département</th>
                        <th style="padding:10px 16px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb;">Agence</th>
                        <th style="padding:10px 16px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb;">Rôle actuel</th>
                        <th style="padding:10px 16px; text-align:center; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb;">Statut</th>
                        @if($canEdit)
                            <th style="padding:10px 16px; text-align:center; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb;">Action</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse($users as $user)
                        @php $active = $user->isActive(); @endphp
                        <tr wire:key="user-{{ $user->id }}" style="border-bottom:1px solid #f3f4f6; {{ $active ? '' : 'opacity:.6;' }}"
                            onmouseover="this.style.background='#F7F8FC'"
                            onmouseout="this.style.background='transparent'">

                            <td style="padding:10px 16px; color:#9ca3af;">
                                {{ $users->firstItem() + $loop->index }}
                            </td>

                            <td style="padding:10px 16px;">
                                <div style="display:flex; align-items:center; gap:10px;">
                                    <div style="width:32px; height:32px; border-radius:50%; background:{{ $active ? '#1B2F6E' : '#9ca3af' }}; display:flex; align-items:center; justify-content:center; color:#fff; font-size:11px; font-weight:700; flex-shrink:0;">
                                        {{ strtoupper(mb_substr($user->name, 0, 2)) }}
                                    </div>
                                    <div>
                                        <p style="font-weight:600; color:#111827; margin:0; font-size:12px;">{{ $user->name }}</p>
                                        <p style="color:#9ca3af; margin:0; font-size:11px;">{{ $user->email }}</p>
                                        @if($user->job_title)
                                            <p style="color:#6b7280; margin:1px 0 0; font-size:10px;">{{ $user->job_title }}</p>
                                        @endif
                                    </div>
                                </div>
                            </td>

                            <td style="padding:10px 16px; color:#374151; white-space:nowrap;">
                                <p style="margin:0;">{{ $user->phone ?: '—' }}</p>
                                @if($user->matricule)
                                    <p style="margin:1px 0 0; color:#9ca3af; font-size:10px;">Mat. {{ $user->matricule }}</p>
                                @endif
                            </td>

                            <td style="padding:10px 16px; color:#374151;">
                                @if($user->department)
                                    <span style="background:#f3f4f6; color:#374151; font-size:10px; font-weight:600; padding:2px 8px; border-radius:8px;">
                                        {{ $user->department->name }}
                                    </span>
                                @else
                                    <span style="color:#9ca3af; font-size:11px;">—</span>
                                @endif
                            </td>

                            <td style="padding:10px 16px; color:#374151;">
                                @if($user->agency)
                                    <span style="background:#E8ECF8; color:#1B2F6E; font-size:10px; font-weight:600; padding:2px 8px; border-radius:8px;" title="{{ $user->agency->city }}">
                                        {{ $user->agency->label() }}
                                    </span>
                                @else
                                    <span style="color:#9ca3af; font-size:11px;">—</span>
                                @endif
                            </td>

                            <td style="padding:10px 16px;">
                                @if($user->roles->isNotEmpty())
                                    @php $rc = $roleColors[$user->roles->first()->name] ?? $defaultRc; @endphp
                                    <span style="background:{{ $rc['bg'] }}; color:{{ $rc['color'] }}; font-size:10px; font-weight:700; padding:3px 10px; border-radius:12px;">
                                        {{ $user->roles->first()->name }}
                                    </span>
                                @else
                                    <span style="background:#FDECEA; color:#7F1D1D; font-size:10px; font-weight:600; padding:3px 10px; border-radius:12px;">
                                        Aucun rôle
                                    </span>
                                @endif
                            </td>

                            <td style="padding:10px 16px; text-align:center;">
                                @if($active)
                                    <span style="background:#E5F5ED; color:#005C2B; font-size:10px; font-weight:700; padding:3px 10px; border-radius:12px;">Actif</span>
                                @else
                                    <span style="background:#FDECEA; color:#7F1D1D; font-size:10px; font-weight:700; padding:3px 10px; border-radius:12px;">Désactivé</span>
                                @endif
                            </td>

                            @if($canEdit)
                                <td style="padding:10px 16px; text-align:center;">
                                    <button wire:click="ouvrirEdition({{ $user->id }})"
                                            style="background:#1B2F6E; color:#fff; font-size:11px; font-weight:600; padding:6px 14px; border-radius:8px; border:none; cursor:pointer; display:inline-flex; align-items:center; gap:5px;">
                                        <svg width="11" height="11" viewBox="0 0 16 16" fill="none" stroke="white" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M11 2l3 3-8 8H3v-3l8-8z"/>
                                        </svg>
                                        Modifier
                                    </button>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $canEdit ? 8 : 7 }}" style="padding:40px; text-align:center; color:#9ca3af; font-size:13px;">
                                Aucun utilisateur trouvé.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($users->hasPages())
            <div style="padding:12px 16px; border-top:1px solid #e5e7eb;">
                {{ $users->links() }}
            </div>
        @endif
    </div>

    {{-- MODAL MODIFICATION --}}
    @if($showEditModal)
        <div wire:click="fermerModal"
             style="position:fixed; inset:0; background:rgba(0,0,0,0.45); z-index:998;"></div>

        <div style="position:fixed; top:50%; left:50%; transform:translate(-50%,-50%);
                    width:min(640px,95vw); max-height:calc(100vh - 40px); display:flex; flex-direction:column; background:#fff; border-radius:14px; z-index:999; box-shadow:0 20px 60px rgba(0,0,0,0.2);">

            <div style="padding:16px 20px; border-bottom:1px solid #e5e7eb; display:flex; align-items:center; justify-content:space-between; flex-shrink:0;">
                <div>
                    <p style="font-size:14px; font-weight:700; color:#111827; margin:0;">Modifier l'utilisateur</p>
                    <p style="font-size:11px; color:#9ca3af; margin:2px 0 0;">{{ $editName }} — {{ $editEmail }}</p>
                </div>
                <button wire:click="fermerModal"
                        style="width:28px; height:28px; border-radius:7px; border:1px solid #e5e7eb; background:#f9fafb; cursor:pointer; display:flex; align-items:center; justify-content:center;">
                    <svg width="12" height="12" viewBox="0 0 12 12" fill="none">
                        <path d="M1 1l10 10M11 1L1 11" stroke="#6b7280" stroke-width="1.5" stroke-linecap="round"/>
                    </svg>
                </button>
            </div>

            <div style="padding:20px; overflow-y:auto; flex:1 1 auto; min-height:0;">

                {{-- INFORMATIONS --}}
                <p style="{{ $sect }}">Informations</p>
                <div style="display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:12px; margin-bottom:20px;">
                    <div>
                        <label style="{{ $lbl }}">Nom complet <span style="color:#E24B4A;">*</span></label>
                        <input type="text" wire:model="editName" style="{{ $inp }}">
                        @error('editName') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label style="{{ $lbl }}">Email <span style="color:#E24B4A;">*</span></label>
                        <input type="email" wire:model="editEmail" style="{{ $inp }}">
                        @error('editEmail') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label style="{{ $lbl }}">Téléphone</label>
                        <input type="text" wire:model="editPhone" inputmode="tel" placeholder="Ex: 77 12 34 56" style="{{ $inp }}">
                        @error('editPhone') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label style="{{ $lbl }}">Matricule</label>
                        <input type="text" wire:model="editMatricule" style="{{ $inp }}">
                        @error('editMatricule') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <div style="grid-column:1 / -1;">
                        <label style="{{ $lbl }}">Poste</label>
                        <input type="text" wire:model="editJobTitle" placeholder="Ex: Analyste finance" style="{{ $inp }}">
                        @error('editJobTitle') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                </div>

                {{-- ACCÈS --}}
                <p style="{{ $sect }}">Accès</p>
                <div style="display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:12px; margin-bottom:14px;">
                    <div>
                        <label style="{{ $lbl }}">Département</label>
                        <select wire:model="selectedDept" style="{{ $inp }}">
                            <option value="">— Aucun département —</option>
                            @foreach($departments as $dept)
                                <option value="{{ $dept->id }}">{{ $dept->name }} ({{ $dept->code }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label style="{{ $lbl }}">Agence</label>
                        <select wire:model="selectedAgency" style="{{ $inp }}">
                            <option value="">— Aucune agence —</option>
                            @foreach($agencies as $agency)
                                <option value="{{ $agency->id }}">{{ $agency->label() }}{{ $agency->is_active ? '' : ' (désactivée)' }}</option>
                            @endforeach
                        </select>
                        @error('selectedAgency') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div style="margin-bottom:14px;">
                    <label style="{{ $lbl }}">Rôle <span style="color:#E24B4A;">*</span></label>
                    @if($editingSelf)
                        <p style="font-size:11px; color:#7A4F00; background:#FFF3D0; border-radius:6px; padding:6px 10px; margin:0 0 8px;">
                            C'est votre propre compte : votre rôle et votre statut ne peuvent pas être modifiés ici.
                        </p>
                    @endif
                    <div style="display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:8px;">
                        @foreach($roles as $role)
                            @php
                                $rc = $roleColors[$role->name] ?? $defaultRc;
                                $isSelected = $selectedRole === $role->name;
                            @endphp
                            <label wire:key="role-{{ $role->id }}"
                                   style="display:flex; align-items:center; gap:12px; padding:10px 14px; border-radius:8px; cursor:{{ $editingSelf ? 'not-allowed' : 'pointer' }};
                                          border:2px solid {{ $isSelected ? $rc['border'] : '#e5e7eb' }};
                                          background:{{ $isSelected ? $rc['bg'] : '#fff' }};">
                                <input type="radio" wire:model.live="selectedRole" value="{{ $role->name }}" @disabled($editingSelf) style="accent-color:#1B2F6E;">
                                <div style="flex:1;">
                                    <p style="font-size:12px; font-weight:700; color:{{ $rc['color'] }}; margin:0;">{{ $role->name }}</p>
                                    <p style="font-size:10px; color:#9ca3af; margin:2px 0 0;">{{ $role->permissions_count }} permissions</p>
                                </div>
                            </label>
                        @endforeach
                    </div>
                    @error('selectedRole') <p style="{{ $err }}">{{ $message }}</p> @enderror
                </div>

                <label style="display:flex; align-items:center; gap:10px; padding:10px 14px; border-radius:8px; border:1px solid {{ $editActive ? '#a7d7b8' : '#f5a8a8' }}; background:{{ $editActive ? '#F3FBF6' : '#FEF4F3' }}; margin-bottom:20px; cursor:{{ $editingSelf ? 'not-allowed' : 'pointer' }};">
                    <input type="checkbox" wire:model.live="editActive" @disabled($editingSelf) style="accent-color:#1B2F6E; width:16px; height:16px;">
                    <div>
                        <p style="font-size:12px; font-weight:700; color:#111827; margin:0;">Compte actif</p>
                        <p style="font-size:10px; color:#6b7280; margin:2px 0 0;">
                            Décoché : l'utilisateur ne peut plus se connecter et ses sessions ouvertes sont fermées. Son historique est conservé.
                        </p>
                    </div>
                </label>

                {{-- MOT DE PASSE --}}
                <p style="{{ $sect }}">Réinitialiser le mot de passe</p>
                @if($editingSelf)
                    <p style="font-size:11px; color:#6b7280; margin:0;">Pour votre propre mot de passe, passez par « Mon profil ».</p>
                @else
                    <div x-data="{ show: false }" style="border:1px solid #e5e7eb; border-radius:10px; padding:14px; background:#FAFBFD;">
                        @if($passwordResetDone)
                            <div style="background:#E5F5ED; color:#005C2B; border-radius:7px; padding:8px 12px; font-size:12px; font-weight:600; margin-bottom:12px;">
                                Mot de passe réinitialisé. Communiquez-le à l'utilisateur ; ses sessions ouvertes ont été fermées.
                            </div>
                        @endif
                        <p style="font-size:11px; color:#6b7280; margin:0 0 10px;">
                            Saisissez un mot de passe temporaire (8 caractères minimum). L'utilisateur pourra le garder ou le changer dans « Mon profil ».
                        </p>
                        <div style="display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:12px;">
                            <div>
                                <label style="{{ $lbl }}">Nouveau mot de passe</label>
                                <input :type="show ? 'text' : 'password'" wire:model="resetPassword" autocomplete="new-password" style="{{ $inp }}">
                                @error('resetPassword') <p style="{{ $err }}">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label style="{{ $lbl }}">Confirmer</label>
                                <input :type="show ? 'text' : 'password'" wire:model="resetPasswordConfirm" autocomplete="new-password" style="{{ $inp }}">
                                @error('resetPasswordConfirm') <p style="{{ $err }}">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        <div style="display:flex; align-items:center; justify-content:space-between; gap:10px; margin-top:12px; flex-wrap:wrap;">
                            <label style="font-size:11px; color:#6b7280; display:flex; align-items:center; gap:6px; cursor:pointer;">
                                <input type="checkbox" x-model="show"> Afficher
                            </label>
                            <button wire:click="reinitialiserMotDePasse"
                                    wire:confirm="Réinitialiser le mot de passe de {{ $editName }} ? Ses sessions ouvertes seront fermées."
                                    wire:loading.attr="disabled" wire:target="reinitialiserMotDePasse"
                                    style="background:#7A4F00; color:#fff; font-size:12px; font-weight:600; padding:8px 16px; border-radius:8px; border:none; cursor:pointer;">
                                <span wire:loading.remove wire:target="reinitialiserMotDePasse">Réinitialiser le mot de passe</span>
                                <span wire:loading wire:target="reinitialiserMotDePasse">Réinitialisation...</span>
                            </button>
                        </div>
                    </div>
                @endif
            </div>

            <div style="padding:12px 20px; border-top:1px solid #e5e7eb; display:flex; justify-content:flex-end; gap:10px; flex-shrink:0;">
                <button wire:click="fermerModal"
                        style="background:#f3f4f6; color:#374151; font-size:13px; font-weight:500; padding:8px 20px; border-radius:8px; border:1px solid #e5e7eb; cursor:pointer;">
                    Fermer
                </button>
                <button wire:click="sauvegarder"
                        wire:loading.attr="disabled"
                        wire:target="sauvegarder"
                        style="background:#1B2F6E; color:#fff; font-size:13px; font-weight:600; padding:8px 20px; border-radius:8px; border:none; cursor:pointer; display:flex; align-items:center; gap:7px;">
                    <span wire:loading.remove wire:target="sauvegarder">Enregistrer</span>
                    <span wire:loading wire:target="sauvegarder">Sauvegarde...</span>
                </button>
            </div>
        </div>
    @endif


    {{-- MODAL CRÉER UTILISATEUR --}}
    @if($showCreateModal)
        <div wire:click="fermerCreateModal"
             style="position:fixed; inset:0; background:rgba(0,0,0,0.45); z-index:998;"></div>

        <div style="position:fixed; top:50%; left:50%; transform:translate(-50%,-50%);
                    width:min(640px,95vw); max-height:calc(100vh - 40px); display:flex; flex-direction:column; background:#fff; border-radius:14px; z-index:999; box-shadow:0 20px 60px rgba(0,0,0,0.2);">

            <div style="padding:16px 20px; border-bottom:1px solid #e5e7eb; display:flex; align-items:center; justify-content:space-between; flex-shrink:0;">
                <div>
                    <p style="font-size:14px; font-weight:700; color:#111827; margin:0;">Nouvel utilisateur</p>
                    <p style="font-size:11px; color:#9ca3af; margin:2px 0 0;">Créez un compte et attribuez un rôle.</p>
                </div>
                <button wire:click="fermerCreateModal"
                        style="width:28px; height:28px; border-radius:7px; border:1px solid #e5e7eb; background:#f9fafb; cursor:pointer; display:flex; align-items:center; justify-content:center;">
                    <svg width="12" height="12" viewBox="0 0 12 12" fill="none">
                        <path d="M1 1l10 10M11 1L1 11" stroke="#6b7280" stroke-width="1.5" stroke-linecap="round"/>
                    </svg>
                </button>
            </div>

            <div style="padding:20px; overflow-y:auto; flex:1 1 auto; min-height:0;">
                <div style="display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:14px;">
                    <div>
                        <label style="{{ $lbl }}">Nom complet <span style="color:#E24B4A;">*</span></label>
                        <input type="text" wire:model="newName" placeholder="Ex: Ahmed Omar" style="{{ $inp }}">
                        @error('newName') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label style="{{ $lbl }}">Email <span style="color:#E24B4A;">*</span></label>
                        <input type="email" wire:model="newEmail" placeholder="Ex: ahmed@d-money.dj" style="{{ $inp }}">
                        @error('newEmail') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label style="{{ $lbl }}">Téléphone</label>
                        <input type="text" wire:model="newPhone" inputmode="tel" placeholder="Facultatif" style="{{ $inp }}">
                        @error('newPhone') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label style="{{ $lbl }}">Matricule</label>
                        <input type="text" wire:model="newMatricule" placeholder="Facultatif" style="{{ $inp }}">
                        @error('newMatricule') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label style="{{ $lbl }}">Poste</label>
                        <input type="text" wire:model="newJobTitle" placeholder="Facultatif" style="{{ $inp }}">
                        @error('newJobTitle') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label style="{{ $lbl }}">Mot de passe <span style="color:#E24B4A;">*</span></label>
                        <input type="password" wire:model="newPassword" placeholder="Min. 8 caractères" autocomplete="new-password" style="{{ $inp }}">
                        @error('newPassword') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label style="{{ $lbl }}">Département</label>
                        <select wire:model="newDept" style="{{ $inp }}">
                            <option value="">— Aucun département —</option>
                            @foreach($departments as $dept)
                                <option value="{{ $dept->id }}">{{ $dept->name }} ({{ $dept->code }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label style="{{ $lbl }}">Agence</label>
                        <select wire:model="newAgency" style="{{ $inp }}">
                            <option value="">— Aucune agence —</option>
                            @foreach($agencies as $agency)
                                <option value="{{ $agency->id }}">{{ $agency->label() }}</option>
                            @endforeach
                        </select>
                        @error('newAgency') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                    <div style="grid-column:1 / -1;">
                        <label style="{{ $lbl }}">Rôle <span style="color:#E24B4A;">*</span></label>
                        <select wire:model="newRole" style="{{ $inp }}">
                            <option value="">— Choisir un rôle —</option>
                            @foreach($roles as $role)
                                <option value="{{ $role->name }}">{{ $role->name }}</option>
                            @endforeach
                        </select>
                        @error('newRole') <p style="{{ $err }}">{{ $message }}</p> @enderror
                    </div>
                </div>
            </div>

            <div style="padding:12px 20px; border-top:1px solid #e5e7eb; display:flex; justify-content:flex-end; gap:10px; flex-shrink:0;">
                <button wire:click="fermerCreateModal"
                        style="background:#f3f4f6; color:#374151; font-size:13px; font-weight:500; padding:8px 20px; border-radius:8px; border:1px solid #e5e7eb; cursor:pointer;">
                    Annuler
                </button>
                <button wire:click="creerUtilisateur"
                        wire:loading.attr="disabled"
                        wire:target="creerUtilisateur"
                        style="background:#1B2F6E; color:#fff; font-size:13px; font-weight:600; padding:8px 22px; border-radius:8px; border:none; cursor:pointer; display:flex; align-items:center; gap:7px;">
                    <span wire:loading.remove wire:target="creerUtilisateur">Créer l'utilisateur</span>
                    <span wire:loading wire:target="creerUtilisateur">Création...</span>
                </button>
            </div>
        </div>
    @endif
</div>
