<?php

namespace App\Http\Controllers;

use App\Services\AuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    // ─── GET /api/dashboard ───────────────────────────────────────────────────
    // Returns everything main.php needs on load:
    //  - logged-in user meta (role, pharmacy, locations)
    //  - current pharmacy short name
    //  - pharmacy location list for the user
    //  - whether multi-location picker should show (popupFlag)

    public function index(Request $request)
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

        $meta      = AuthService::buildUserMeta($user);
        $locations = $meta['pharmacy_locations'];
        $pharmacyId = $meta['pharmacy_id'];

        $shortName = $pharmacyId
            ? (DB::selectOne("SELECT short_name FROM pharmacy_list WHERE pharmacy_id = ?", [$pharmacyId])?->short_name ?? '')
            : '';

        // Full pharmacy name (shown in location bar)
        $pharmacyName = $pharmacyId
            ? (DB::selectOne("SELECT name FROM pharmacy_list WHERE pharmacy_id = ?", [$pharmacyId])?->name ?? '')
            : '';

        // popup flag: show location picker when user has > 1 location
        $popupFlag = count($locations) > 1;

        return response()->json([
            'user'          => $meta,
            'pharmacy'      => [
                'id'         => $pharmacyId,
                'short_name' => $shortName,
                'name'       => $pharmacyName,
            ],
            'popup_flag'    => $popupFlag,
            'locations'     => $locations,
        ]);
    }

    // ─── GET /api/dashboard/users ─────────────────────────────────────────────
    // Returns active users at facility_id=3 for the notification send panel
    // Mirrors the query in main.php chat panel:
    //   SELECT id, concat(fname,' ',lname) FROM users WHERE active=1 AND facility_id='3' AND username != ?

    public function users(Request $request)
    {
        $username = $request->user()->username;

        $rows = DB::select(
            "SELECT u.id, CONCAT(COALESCE(u.fname,''), ' ', COALESCE(u.lname,'')) AS full_name
             FROM users u
             WHERE u.active = 1
               AND u.facility_id = '3'
               AND u.username != ?
             ORDER BY u.fname, u.lname",
            [$username]
        );

        return response()->json(array_map(fn($r) => (array) $r, $rows));
    }

    // ─── GET /api/dashboard/pharmacy-locations ────────────────────────────────
    // Returns all pharmacy locations available to this user with name + id
    // Used by the location picker popup (adminRoleBase.php)

    public function pharmacyLocations(Request $request)
    {
        $username = $request->user()->username;

        $rows = DB::select(
            "SELECT ga.pharmacy_location AS pharmacy_id, pl.name, pl.short_name
             FROM gacl_group_pharmacy_location_access ga
             LEFT JOIN pharmacy_list pl ON pl.pharmacy_id = ga.pharmacy_location
             WHERE ga.username = ?",
            [$username]
        );

        return response()->json(array_map(fn($r) => (array) $r, $rows));
    }
}
