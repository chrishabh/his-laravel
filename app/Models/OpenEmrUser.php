<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\HasApiTokens;

class OpenEmrUser extends Authenticatable
{
    use HasApiTokens;

    protected $table = 'users';
    public $timestamps = false;
    protected $hidden = ['password'];
    protected $fillable = ['username', 'fname', 'lname', 'email', 'active', 'pharmacy_id'];

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    /**
     * Override Passport's provider lookup — always return our provider name.
     */
    public function getProviderName(): string
    {
        return 'openemr_users';
    }
}
