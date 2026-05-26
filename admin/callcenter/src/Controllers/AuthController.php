<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\{DB, JWT, Request, Response, Validator};
use App\Models\{UserModel, CompanyModel};

final class AuthController
{
    private JWT $jwt;

    public function __construct()
    {
        $cfg       = require dirname(__DIR__, 2) . '/config/config.php';
        $this->jwt = new JWT($cfg['jwt']['secret'], $cfg['jwt']['ttl']);
    }

    /** POST /api/v1/auth/login */
    public function login(Request $req): never
    {
        $v = Validator::make($req->all(), [
            'user_id'    => 'required|min:2|max:50',
            'password'   => 'required|min:4',
            'company_id' => 'required|min:2|max:50',
        ]);
        if ($v->fails()) Response::error('Validation failed', 422, $v->errors());

        $userId    = strtolower(trim($req->body('user_id')));
        $password  = $req->body('password');
        $companyId = strtoupper(trim($req->body('company_id')));

        // Verify company is active
        $company = CompanyModel::findById($companyId);
        if (!$company || (string) $company['CompanyStatus'] !== '1') {
            Response::error('Company not found or inactive', 403);
        }

        // Authenticate user
        $user = UserModel::authenticate($userId, $password, $companyId);
        if (!$user) {
            Response::error('Invalid credentials', 401);
        }

        // Build JWT
        $token = $this->jwt->encode([
            'sub'  => $userId,
            'comp' => $companyId,
            'role' => strtolower($user['Designation'] ?? 'caller'),
        ]);

        $claims = $this->jwt->decode($token);
        $jti    = $claims['jti'];
        $exp    = $claims['exp'];
        $stamp  = date('Y-m-d H:i:s');

        DB::beginTransaction();
        try {
            // Revoke old sessions
            DB::execute("DELETE FROM LogedUsers WHERE UserID = ?", [$userId]);

            // Store new session
            DB::execute(
                "INSERT INTO LogedUsers (UserID, CompanyID, LoginKey, AddStamp) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE LoginKey = ?, AddStamp = ?",
                [$userId, $companyId, $jti, $stamp, $jti, $stamp]
            );

            // Update last login
            DB::execute(
                "UPDATE LoginDetails SET LastLogin = ? WHERE UserID = ? AND CompanyID = ?",
                [$stamp, $userId, $companyId]
            );

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollback();
            Response::error('Login failed', 500);
        }

        Response::success([
            'token'      => $token,
            'expires_at' => date('Y-m-d H:i:s', $exp),
            'user' => [
                'id'          => $userId,
                'name'        => $user['FullName'],
                'designation' => $user['Designation'],
                'departments' => $user['Departments'] ?? '',
                'company_id'  => $companyId,
                'company'     => $user['CompanyName'],
                'mobile'      => $user['Mobile'] ?? '',
                'email'       => $user['Email'] ?? '',
            ],
        ], 'Login successful');
    }

    /** POST /api/v1/auth/logout */
    public function logout(Request $req): never
    {
        if ($req->user) {
            DB::execute("DELETE FROM LogedUsers WHERE UserID = ?", [$req->user['UserID']]);
        }
        Response::success(null, 'Logged out');
    }

    /** GET /api/v1/auth/me */
    public function me(Request $req): never
    {
        $u = $req->user;
        Response::success([
            'id'          => $u['UserID'],
            'name'        => $u['FullName'],
            'designation' => $u['Designation'],
            'departments' => $u['Departments'] ?? '',
            'company_id'  => $u['CompanyID'],
            'company'     => $u['CompanyName'],
            'mobile'      => $u['Mobile'] ?? '',
            'email'       => $u['Email'] ?? '',
            'last_login'  => $u['LastLogin'] ?? null,
        ]);
    }

    /** POST /api/v1/auth/change-password */
    public function changePassword(Request $req): never
    {
        $v = Validator::make($req->all(), [
            'current_password' => 'required',
            'new_password'     => 'required|min:6',
        ]);
        if ($v->fails()) Response::error('Validation failed', 422, $v->errors());

        $u       = $req->user;
        $current = DB::scalar(
            "SELECT UserPassword FROM LoginDetails WHERE UserID = ? AND CompanyID = ?",
            [$u['UserID'], $u['CompanyID']]
        );

        $ok = str_starts_with($current, '$2y$')
            ? password_verify($req->body('current_password'), $current)
            : $req->body('current_password') === $current;

        if (!$ok) Response::error('Current password is incorrect', 400);

        $hash = password_hash($req->body('new_password'), PASSWORD_BCRYPT);
        DB::execute(
            "UPDATE LoginDetails SET UserPassword = ? WHERE UserID = ? AND CompanyID = ?",
            [$hash, $u['UserID'], $u['CompanyID']]
        );

        Response::success(null, 'Password changed successfully');
    }
}
