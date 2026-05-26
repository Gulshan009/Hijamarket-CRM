<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\{Request, Response, Validator};
use App\Models\CompanyModel;

final class CompanyController
{
    /** GET /api/v1/companies  (superadmin only) */
    public function index(Request $req): never
    {
        $result = CompanyModel::list(
            $req->page(),
            $req->perPage(),
            array_filter([
                'status' => $req->query('status'),
                'search' => $req->query('q'),
            ])
        );
        Response::paginated($result['rows'], $req->page(), $req->perPage(), $result['total']);
    }

    /** GET /api/v1/companies/{id} */
    public function show(Request $req): never
    {
        $company = CompanyModel::findById($req->param('id'));
        if (!$company) Response::error('Company not found', 404);
        Response::success($company);
    }

    /** POST /api/v1/companies */
    public function store(Request $req): never
    {
        $v = Validator::make($req->all(), [
            'company_id' => 'required|min:2|max:20',
            'name'       => 'required|min:2|max:200',
        ]);
        if ($v->fails()) Response::error('Validation failed', 422, $v->errors());

        $existing = CompanyModel::findById(strtoupper($req->body('company_id')));
        if ($existing) Response::error('Company ID already exists', 409);

        $id = CompanyModel::create($req->all(), $req->user['UserID']);
        Response::success(['company_id' => $id], 'Company created', 201);
    }

    /** PUT /api/v1/companies/{id} */
    public function update(Request $req): never
    {
        $company = CompanyModel::findById($req->param('id'));
        if (!$company) Response::error('Company not found', 404);

        CompanyModel::update($req->param('id'), $req->all(), $req->user['UserID']);
        Response::success(null, 'Company updated');
    }

    /** GET /api/v1/companies/{id}/departments */
    public function departments(Request $req): never
    {
        $depts = CompanyModel::departments($req->param('id'));
        Response::success($depts);
    }

    /** GET /api/v1/companies/{id}/responses?department=X */
    public function responses(Request $req): never
    {
        $responses = CompanyModel::responses($req->param('id'), $req->query('department'));
        Response::success($responses);
    }
}
