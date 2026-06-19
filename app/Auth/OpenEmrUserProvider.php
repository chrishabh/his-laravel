<?php

namespace App\Auth;

use App\Models\OpenEmrUser;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Support\Facades\DB;

class OpenEmrUserProvider extends EloquentUserProvider
{
    public function __construct()
    {
        parent::__construct(new BcryptHasher, OpenEmrUser::class);
    }

    public function retrieveByCredentials(array $credentials): ?Authenticatable
    {
        if (empty($credentials['username'])) {
            return null;
        }

        return $this->model::where('username', $credentials['username'])
            ->where('active', 1)
            ->first();
    }

    public function validateCredentials(Authenticatable $user, array $credentials): bool
    {
        $password = $credentials['password'] ?? '';

        $secure = DB::table('users_secure')
            ->where('username', $user->username)
            ->first();

        if ($secure) {
            return $this->oemrPasswordHash($password, $secure->salt) === $secure->password;
        }

        // Fallback: legacy md5/sha1
        $dbPassword = DB::table('users')
            ->where('username', $user->username)
            ->value('password');

        if (!$dbPassword) return false;

        $len = strlen($dbPassword);
        if ($len === 32) return md5($password) === $dbPassword;
        if ($len === 40) return sha1($password) === $dbPassword;

        return false;
    }

    /**
     * Replicates OpenEMR's oemr_password_hash() — blowfish via crypt() or $SHA1$ fallback.
     */
    private function oemrPasswordHash(string $plaintext, string $salt): string
    {
        if (str_starts_with($salt, '$SHA1$')) {
            return '$SHA1$' . sha1($salt . $plaintext);
        }

        return crypt($plaintext, $salt);
    }
}
