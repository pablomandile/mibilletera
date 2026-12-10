<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Observers\UserObserver;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[ObservedBy(UserObserver::class)]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';
    public const ROLE_USER = 'user';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'google_id',
        'avatar',
        'default_currency',
        'dollar_type_expense',
        'dollar_type_income',
        'locale',
        'timezone',
        'month_start_day',
        'theme',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'month_start_day' => 'integer',
            'terminos_aceptados_en' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * Deja la constancia de haber aceptado los términos y la privacidad vigentes.
     * Va con forceFill: no son campos que un formulario pueda mandar.
     */
    public function aceptarTerminos(): void
    {
        $this->forceFill([
            'terminos_version' => config('legales.version'),
            'terminos_aceptados_en' => now(),
        ])->save();
    }

    public function aceptoTerminosVigentes(): bool
    {
        return $this->terminos_version !== null
            && $this->terminos_version === config('legales.version');
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    /**
     * Si puede usar la app. Las cuentas nuevas esperan a que un admin las
     * autorice; un admin siempre está aprobado (si no, nadie podría aprobar).
     */
    public function isApproved(): bool
    {
        return $this->isAdmin() || $this->approved_at !== null;
    }

    /**
     * `approved_at` va con forceFill: no es un campo que un formulario pueda
     * mandar, igual que `role`.
     */
    public function approve(): void
    {
        $this->forceFill(['approved_at' => $this->approved_at ?? now()])->save();
    }

    public function revokeApproval(): void
    {
        $this->forceFill(['approved_at' => null])->save();
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function supercategories(): HasMany
    {
        return $this->hasMany(Supercategory::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function budgets(): HasMany
    {
        return $this->hasMany(Budget::class);
    }

    public function recurringTransactions(): HasMany
    {
        return $this->hasMany(RecurringTransaction::class);
    }

    public function reminders(): HasMany
    {
        return $this->hasMany(Reminder::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }

    public function importedMovements(): HasMany
    {
        return $this->hasMany(ImportedMovement::class);
    }

    public function merchantCategories(): HasMany
    {
        return $this->hasMany(MerchantCategory::class);
    }
}
