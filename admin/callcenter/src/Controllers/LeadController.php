<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\{Request, Response, Validator};
use App\Models\LeadModel;

final class LeadController
{
    /** GET /api/v1/leads */
    public function index(Request $req): never
    {
        $companyId = $req->user['CompanyID'];
        $filters = array_filter([
            'response'   => $req->query('response'),
            'department' => $req->query('department'),
            'issued_to'  => $req->query('issued_to'),
            'search'     => $req->query('q'),
            'city'       => $req->query('city'),
            'data_code'  => $req->query('data_code'),
            'date_from'  => $req->query('date_from'),
            'date_to'    => $req->query('date_to'),
            'sort'       => $req->query('sort'),
            'dir'        => $req->query('dir'),
        ]);

        $result = LeadModel::list($companyId, $filters, $req->page(), $req->perPage());
        Response::paginated($result['rows'], $req->page(), $req->perPage(), $result['total']);
    }

    /** GET /api/v1/leads/{id} */
    public function show(Request $req): never
    {
        $lead = LeadModel::findById((int) $req->param('id'), $req->user['CompanyID']);
        if (!$lead) Response::error('Lead not found', 404);
        Response::success($lead);
    }

    /** POST /api/v1/leads */
    public function store(Request $req): never
    {
        $v = Validator::make($req->all(), [
            'full_name' => 'required|min:2|max:200',
            'mobile'    => 'required|mobile',
        ]);
        if ($v->fails()) Response::error('Validation failed', 422, $v->errors());

        $u  = $req->user;
        $id = LeadModel::create($u['CompanyID'], $u['CompanyName'], $u['UserID'], $req->all());
        Response::success(['id' => $id], 'Lead created', 201);
    }

    /** POST /api/v1/leads/bulk */
    public function bulk(Request $req): never
    {
        $leads = $req->body('leads');
        if (!is_array($leads) || count($leads) === 0) {
            Response::error('leads array is required and must not be empty', 422);
        }
        if (count($leads) > 5000) {
            Response::error('Maximum 5000 leads per bulk import', 422);
        }

        $u = $req->user;
        $result = LeadModel::bulkCreate($u['CompanyID'], $u['CompanyName'], $u['UserID'], $leads);
        Response::success($result, "Import complete: {$result['created']} created, {$result['skipped']} skipped", 201);
    }

    /** PUT /api/v1/leads/{id} */
    public function update(Request $req): never
    {
        $u    = $req->user;
        $lead = LeadModel::findById((int) $req->param('id'), $u['CompanyID']);
        if (!$lead) Response::error('Lead not found', 404);

        LeadModel::update((int) $req->param('id'), $u['CompanyID'], $req->all(), $u['UserID']);
        Response::success(null, 'Lead updated');
    }

    /** DELETE /api/v1/leads/{id} */
    public function destroy(Request $req): never
    {
        $deleted = LeadModel::delete((int) $req->param('id'), $req->user['CompanyID']);
        if (!$deleted) Response::error('Lead not found', 404);
        Response::success(null, 'Lead deleted');
    }

    /** GET /api/v1/leads/issue?department=X  — assign next lead to caller */
    public function issue(Request $req): never
    {
        $dept = $req->query('department', '');
        if (empty($dept)) Response::error('department is required', 422);

        $u    = $req->user;
        $lead = LeadModel::issue($u['CompanyID'], $u['UserID'], $dept);

        if (!$lead) Response::success(null, 'No leads available in this department');
        Response::success($lead);
    }

    /** POST /api/v1/leads/{id}/respond */
    public function respond(Request $req): never
    {
        $v = Validator::make($req->all(), [
            'response' => 'required|min:1|max:200',
        ]);
        if ($v->fails()) Response::error('Validation failed', 422, $v->errors());

        $u = $req->user;
        LeadModel::respond((int) $req->param('id'), $u['CompanyID'], $u['UserID'], $req->all());
        Response::success(null, 'Response saved');
    }

    /** GET /api/v1/leads/{id}/history */
    public function history(Request $req): never
    {
        $history = LeadModel::callHistory((int) $req->param('id'), $req->user['CompanyID']);
        Response::success($history);
    }

    /** POST /api/v1/leads/{id}/call-start */
    public function callStart(Request $req): never
    {
        $u = $req->user;
        LeadModel::callStart((int) $req->param('id'), $u['CompanyID'], $u['UserID']);
        Response::success(null, 'Call started');
    }

    /** POST /api/v1/leads/{id}/call-end */
    public function callEnd(Request $req): never
    {
        $u = $req->user;
        LeadModel::callEnd((int) $req->param('id'), $u['CompanyID'], $u['UserID']);
        Response::success(null, 'Call ended');
    }
}
