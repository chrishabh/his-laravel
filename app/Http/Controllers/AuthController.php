<?php

namespace App\Http\Controllers;

use App\Auth\OpenEmrUserProvider;
use App\Models\OpenEmrUser;
use App\Services\AuthService;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(private AuthService $auth) {}

    // ─── POST /api/login  (HIS Staff — Passport token) ───────────────────────

    public function login(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        $result = $this->auth->validateCredentials($request->username, $request->password);

        if (!$result['success']) {
            return response()->json(['message' => $result['message']], 401);
        }

        $user  = $result['user'];
        $model = OpenEmrUser::find($user->id);
        $token = $model->createToken('api-token')->accessToken;

        return response()->json([
            'token'      => $token,
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'user'       => AuthService::buildUserMeta($user),
        ]);
    }

    // ─── POST /api/logout  (HIS Staff — Passport token) ──────────────────────

    public function logout(Request $request)
    {
        $request->user()->token()->revoke();
        return response()->json(['message' => 'Logged out successfully.']);
    }

    // ─── GET /api/me ──────────────────────────────────────────────────────────

    public function me(Request $request)
    {
        $authUser = $request->user();
        $user = (object) [
            'id'          => $authUser->id,
            'username'    => $authUser->username,
            'fname'       => $authUser->fname,
            'lname'       => $authUser->lname,
            'email'       => $authUser->email,
            'pharmacy_id' => $authUser->pharmacy_id,
        ];
        return response()->json(AuthService::buildUserMeta($user));
    }

    // ─── POST /api/doc/auth  (Doctor login — custom JWT) ─────────────────────

    public function doctorLogin(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        $result = $this->auth->validateCredentials($request->username, $request->password);

        if (!$result['success']) {
            return response()->json(['success' => false, 'code' => 1101, 'message' => $result['message']]);
        }

        $user  = $result['user'];
        $token = $this->auth->issueUserToken($user->id);
        $meta  = AuthService::buildUserMeta($user);

        return response()->json([
            'success'      => true,
            'code'         => 1000,
            'message'      => 'Successful',
            'token_type'   => 'jwt',
            'access_token' => $token,
            'expires_in'   => 3600,
            'full_name'    => trim(($user->fname ?? '') . ' ' . ($user->lname ?? '')),
            'user'         => $meta,
        ]);
    }

    // ─── POST /api/doc/logout ─────────────────────────────────────────────────

    public function doctorLogout(Request $request)
    {
        // Resolve username from Bearer token header (mirrors OpenEMR getUsernameFromUserToken)
        $token    = $request->bearerToken();
        $username = $token ? $this->auth->getUsernameFromUserToken($token) : null;

        // Fallback: client may still send username in the body
        if (!$username) {
            $request->validate(['username' => 'required|string']);
            $username = $request->username;
        }

        $this->auth->revokeUserToken($username);
        return response()->json(['code' => 1000, 'message' => 'Logged out successfully.']);
    }

    // ─── POST /api/driver/auth  (Driver/Ambulance login — custom JWT) ─────────

    public function driverLogin(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        if (!$this->auth->isDriverUser($request->username)) {
            return response()->json(['success' => false, 'code' => 1101, 'message' => 'User not found.']);
        }

        $result = $this->auth->validateCredentials($request->username, $request->password);

        if (!$result['success']) {
            return response()->json(['success' => false, 'code' => 1101, 'message' => $result['message']]);
        }

        $user  = $result['user'];
        $token = $this->auth->issueDriverToken($user->id);

        return response()->json([
            'success' => true,
            'code'    => 1000,
            'message' => 'Successful',
            'data'    => [
                'objects' => [[
                    'token_type'   => 'jwt',
                    'access_token' => $token,
                    'expires_in'   => 3600,
                ]],
            ],
        ]);
    }

    // ─── POST /api/driver/logout ──────────────────────────────────────────────

    public function driverLogout(Request $request)
    {
        // Resolve username from driver JWT Bearer token (mirrors OpenEMR getUsernameFromDriverToken)
        $token    = $request->bearerToken();
        $username = $token ? $this->auth->getUsernameFromDriverToken($token) : null;

        // Fallback: client may still send username in the body
        if (!$username) {
            $request->validate(['username' => 'required|string']);
            $username = $request->username;
        }

        $this->auth->revokeDriverToken($username);
        return response()->json(['code' => 1000, 'message' => 'User logged out successfully.']);
    }
}
