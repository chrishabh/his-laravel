<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class AuthService
{
    private const TOKEN_TTL_SECONDS = 3600;

    // ─── Password Hashing (mirrors OpenEMR oemr_password_hash) ──────────────

    public static function oemrPasswordHash(string $plaintext, string $salt): string
    {
        if (str_starts_with($salt, '$SHA1$')) {
            return '$SHA1$' . sha1($salt . $plaintext);
        }
        return crypt($plaintext, $salt);
    }

    // ─── Role & Pharmacy Helpers ─────────────────────────────────────────────

    public static function getUserRole(string $username): ?string
    {
        $row = DB::selectOne("
            SELECT gag.name
            FROM users u
            JOIN gacl_aro ga ON u.username = ga.value
            JOIN gacl_groups_aro_map gaam ON ga.id = gaam.aro_id
            JOIN gacl_aro_groups gag ON gag.id = gaam.group_id
            WHERE u.username = ?
            LIMIT 1
        ", [$username]);

        return $row?->name;
    }

    public static function getPharmacyLocations(string $username): array
    {
        $rows = DB::select(
            "SELECT pharmacy_location FROM gacl_group_pharmacy_location_access WHERE username = ?",
            [$username]
        );
        return array_column($rows, 'pharmacy_location');
    }

    public static function getPharmacyTableSuffix(string $pharmacyId): ?string
    {
        $row = DB::selectOne(
            "SELECT table_suffix FROM pharmacy_list WHERE pharmacy_id = ?",
            [$pharmacyId]
        );
        return $row?->table_suffix;
    }

    public static function buildUserMeta(object $user): array
    {
        $role      = self::getUserRole($user->username);
        $locations = self::getPharmacyLocations($user->username);
        $pharmacyId = $user->pharmacy_id ?? null;

        // Mirror OpenEMR: if user has exactly one assigned location, use it
        if (count($locations) === 1 && $locations[0] !== null) {
            $pharmacyId = $locations[0];
        }

        $tableSuffix = $pharmacyId ? self::getPharmacyTableSuffix($pharmacyId) : null;

        return [
            'id'                    => $user->id,
            'username'              => $user->username,
            'fname'                 => $user->fname,
            'lname'                 => $user->lname,
            'email'                 => $user->email,
            'pharmacy_id'           => $pharmacyId,
            'default_pharmacy_id'   => $user->pharmacy_id,
            'pharmacy_table_suffix' => $tableSuffix,
            'role'                  => $role,
            'pharmacy_locations'    => $locations,
        ];
    }

    // ─── Credential Validation (used by staff & doctor login) ────────────────

    public function validateCredentials(string $username, string $password): array
    {
        $secure = DB::selectOne(
            "SELECT us.id, us.password, us.salt, u.fname, u.lname, u.email, u.active, u.pharmacy_id
             FROM users_secure us
             INNER JOIN users u ON u.id = us.id
             WHERE BINARY us.username = ?",
            [$username]
        );

        if (!$secure) {
            // Legacy fallback: md5 / sha1 stored directly in users.password
            $legacy = DB::selectOne(
                "SELECT id, username, fname, lname, email, active, pharmacy_id, password FROM users WHERE BINARY username = ?",
                [$username]
            );

            if (!$legacy) {
                return ['success' => false, 'message' => 'User not found.'];
            }

            $len  = strlen((string) $legacy->password);
            $valid = ($len === 32 && md5($password) === $legacy->password)
                  || ($len === 40 && sha1($password) === $legacy->password);

            if (!$valid) {
                return ['success' => false, 'message' => 'Invalid credentials.'];
            }

            if (!$legacy->active) {
                return ['success' => false, 'message' => 'User is not active.'];
            }

            return ['success' => true, 'user' => $legacy];
        }

        if (self::oemrPasswordHash($password, $secure->salt) !== $secure->password) {
            return ['success' => false, 'message' => 'Invalid credentials.'];
        }

        if (!$secure->active) {
            return ['success' => false, 'message' => 'User is not active.'];
        }

        // Attach username to the result object (users_secure query does not select it)
        $secure->username = $username;

        return ['success' => true, 'user' => $secure];
    }

    // ─── JWT (mirrors OpenEMR generate_jwt) ──────────────────────────────────

    public function generateJwt(array $payload): string
    {
        $header = $this->base64urlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body   = $this->base64urlEncode(json_encode($payload));
        $sig    = hash_hmac('SHA256', "$header.$body", 'e-Healthpharmacy2023secret', true);
        return substr($this->base64urlEncode($sig), 0, 40);
    }

    private function base64urlEncode(string $str): string
    {
        return str_replace(['+', '_', '-', '/', '%'], '', base64_encode($str));
    }

    private function jwtPayload(): array
    {
        return [
            'iat' => time(),
            'nbf' => time(),
            'exp' => time() + self::TOKEN_TTL_SECONDS,
        ];
    }

    // ─── Doctor Token ─────────────────────────────────────────────────────────

    public function issueUserToken(int $userId): string
    {
        $token = $this->generateJwt($this->jwtPayload());
        DB::update("UPDATE user_tokens SET is_revoked = 1 WHERE user_id = ?", [$userId]);
        DB::insert(
            "INSERT INTO user_tokens (user_id, token, created_at, expires_at) VALUES (?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND))",
            [$userId, $token, self::TOKEN_TTL_SECONDS]
        );
        return $token;
    }

    public function isValidUserToken(string $token): bool
    {
        $row = DB::selectOne(
            "SELECT id FROM user_tokens WHERE token = ? AND is_revoked = 0 AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()) LIMIT 1",
            [$token]
        );
        return !empty($row);
    }

    public function getUsernameFromUserToken(string $token): ?string
    {
        $row = DB::selectOne(
            "SELECT u.username FROM user_tokens ut
             INNER JOIN users u ON u.id = ut.user_id
             WHERE ut.token = ? AND ut.is_revoked = 0 AND (ut.expires_at IS NULL OR ut.expires_at > NOW())
             LIMIT 1",
            [$token]
        );
        return $row?->username;
    }

    public function revokeUserToken(string $username): void
    {
        DB::update(
            "UPDATE user_tokens ut JOIN users u ON u.id = ut.user_id SET ut.is_revoked = 1 WHERE u.username = ?",
            [$username]
        );
    }

    // ─── Driver Token ─────────────────────────────────────────────────────────

    public function issueDriverToken(int $userId): string
    {
        $token = $this->generateJwt($this->jwtPayload());
        DB::update("UPDATE driver_tokens SET is_revoked = 1 WHERE user_id = ?", [$userId]);
        DB::insert(
            "INSERT INTO driver_tokens (user_id, token, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))",
            [$userId, $token, self::TOKEN_TTL_SECONDS]
        );
        return $token;
    }

    public function isValidDriverToken(string $token): bool
    {
        $row = DB::selectOne(
            "SELECT id FROM driver_tokens WHERE token = ? AND is_revoked = 0 AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1",
            [$token]
        );
        return !empty($row);
    }

    public function getUsernameFromDriverToken(string $token): ?string
    {
        $row = DB::selectOne(
            "SELECT u.username FROM driver_tokens dt
             INNER JOIN users u ON u.id = dt.user_id
             WHERE dt.token = ? AND dt.is_revoked = 0 AND (dt.expires_at IS NULL OR dt.expires_at > NOW())
             LIMIT 1",
            [$token]
        );
        return $row?->username;
    }

    public function revokeDriverToken(string $username): void
    {
        DB::update(
            "UPDATE driver_tokens dt JOIN users u ON u.id = dt.user_id SET dt.is_revoked = 1 WHERE u.username = ?",
            [$username]
        );
    }

    // ─── Driver Role Check ────────────────────────────────────────────────────

    public function isDriverUser(string $username): bool
    {
        $row = DB::selectOne(
            "SELECT gag.value FROM users u
             JOIN gacl_aro ga ON u.username = ga.value
             JOIN gacl_groups_aro_map gaam ON ga.id = gaam.aro_id
             JOIN gacl_aro_groups gag ON gag.id = gaam.group_id
             WHERE u.username LIKE ? LIMIT 1",
            [$username]
        );
        return $row?->value === 'AmbulanceUser';
    }

    // ─── Token-based username resolution (for middleware use) ─────────────────

    public function getUserIdFromUserToken(string $token): ?int
    {
        $row = DB::selectOne(
            "SELECT user_id FROM user_tokens WHERE token = ? AND is_revoked = 0 AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()) LIMIT 1",
            [$token]
        );
        return $row?->user_id;
    }

    public function getUserIdFromDriverToken(string $token): ?int
    {
        $row = DB::selectOne(
            "SELECT user_id FROM driver_tokens WHERE token = ? AND is_revoked = 0 AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1",
            [$token]
        );
        return $row?->user_id;
    }
}
