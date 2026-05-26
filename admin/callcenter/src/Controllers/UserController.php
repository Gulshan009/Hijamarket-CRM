<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\{Request, Response, Validator};
use App\Models\UserModel;

final class UserController
{
    /** GET /api/v1/users */
    public function index(Request $req): never
    {
        $result = UserModel::list(
            $req->user['CompanyID'],
            array_filter([
                'status'      => $req->query('status'),
                'search'      => $req->query('q'),
                'designation' => $req->query('designation'),
            ]),
            $req->page(),
            $req->perPage()
        );
        Response::paginated($result['rows'], $req->page(), $req->perPage(), $result['total']);
    }

    /** GET /api/v1/users/{id} */
    public function show(Request $req): never
    {
        $user = UserModel::findById($req->param('id'), $req->user['CompanyID']);
        if (!$user) Response::error('User not found', 404);

        unset($user['UserPassword']); // never expose password
        Response::success($user);
    }

    /** POST /api/v1/users */
    public function store(Request $req): never
    {
        $v = Validator::make($req->all(), [
            'user_id'     => 'required|min:3|max:50',
            'name'        => 'required|min:2|max:200',
            'password'    => 'required|min:6',
            'designation' => 'required',
        ]);
        if ($v->fails()) Response::error('Validation failed', 422, $v->errors());

        $u = $req->user;

        // Check duplicate user ID in company
        $existing = UserModel::findById(strtolower($req->body('user_id')), $u['CompanyID']);
        if ($existing) Response::error('User ID already exists in this company', 409);

        $userId = UserModel::create($u['CompanyID'], $u['CompanyName'], $req->all());
        Response::success(['user_id' => $userId], 'User created', 201);
    }

    /** PUT /api/v1/users/{id} */
    public function update(Request $req): never
    {
        $u      = $req->user;
        $target = $req->param('id');
        $user   = UserModel::findById($target, $u['CompanyID']);
        if (!$user) Response::error('User not found', 404);

        // Managers cannot edit admins
        if ($u['_level'] < 80 && str_contains(strtolower($user['Designation'] ?? ''), 'admin')) {
            Response::error('Insufficient permissions to edit admin users', 403);
        }

        UserModel::update($target, $u['CompanyID'], $req->all());
        Response::success(null, 'User updated');
    }

    /** DELETE /api/v1/users/{id} */
    public function destroy(Request $req): never
    {
        $u      = $req->user;
        $target = $req->param('id');

        if ($target === $u['UserID']) Response::error('Cannot delete your own account', 400);

        $user = UserModel::findById($target, $u['CompanyID']);
        if (!$user) Response::error('User not found', 404);

        UserModel::delete($target, $u['CompanyID']);
        Response::success(null, 'User deleted');
    }

    /** GET /api/v1/users/{id}/report?from=YYYY-MM-DD&to=YYYY-MM-DD */
    public function report(Request $req): never
    {
        $from = $req->query('from', date('Y-m-01'));
        $to   = $req->query('to', date('Y-m-d'));

        $data = UserModel::workReport($req->param('id'), $req->user['CompanyID'], $from, $to);
        Response::success($data);
    }
}
