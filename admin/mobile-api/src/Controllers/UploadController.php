<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\RateLimit;
use Api\Core\Request;
use Api\Core\Response;

/**
 * Client document uploads: KYC documents (→ crm_documents) and deposit receipts
 * (→ crm_deposits.receipt_file).
 *
 * Files arrive as base64 in a JSON body ({ filename, content_base64, doc_type }).
 * IIS/WAF in front of this site resets binary multipart/form-data POSTs, while
 * JSON sails through — and base64 is exactly what expo-image-picker produces, so
 * this is the reliable path for the mobile client.
 */
final class UploadController
{
    private const MAX_BYTES = 8 * 1024 * 1024; // 8 MB (decoded)
    private const ALLOWED   = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'];

    /** Decode + validate the base64 payload. Returns [bytes, ext, originalName, size]. */
    private static function decode(Request $req): array
    {
        $b64 = (string)$req->input('content_base64', '');
        $b64 = preg_replace('#^data:[^;]+;base64,#', '', $b64); // strip data-URL prefix if present
        if ($b64 === '') Response::error('No file content provided', 422);

        $bytes = base64_decode($b64, true);
        if ($bytes === false) Response::error('File content is not valid base64', 422);
        $size = strlen($bytes);
        if ($size <= 0 || $size > self::MAX_BYTES) Response::error('File must be between 1 byte and 8 MB', 422);

        $orig = $req->str('filename') ?: 'upload';
        $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED[$ext])) Response::error('Only JPG, PNG or PDF files are allowed', 422);

        // Verify the real content type from the decoded bytes.
        if (function_exists('finfo_open')) {
            $mime = finfo_buffer(finfo_open(FILEINFO_MIME_TYPE), $bytes) ?: '';
            if ($mime && !in_array($mime, array_values(self::ALLOWED), true)) {
                Response::error('Unsupported file content', 422);
            }
        }
        return [$bytes, $ext, substr($orig, 0, 200), $size];
    }

    private static function write(string $dir, string $stored, string $bytes): void
    {
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        if (@file_put_contents($dir . $stored, $bytes) === false) Response::error('Could not store the file', 500);
    }

    /** POST /v1/client/kyc  { filename, content_base64, doc_type } */
    public static function kyc(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'kyc', 20, 300);
        $cid     = $req->userId();
        $docType = $req->str('doc_type') ?: 'identity';
        [$bytes, $ext, $orig, $size] = self::decode($req);

        $dir    = defined('KYC_DIR') ? KYC_DIR : (defined('UPLOAD_DIR') ? UPLOAD_DIR . 'kyc/' : __DIR__ . '/../../../../uploads/kyc/');
        $stored = 'kyc_' . $cid . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        self::write($dir, $stored, $bytes);

        \dbAffect(
            "INSERT INTO crm_documents (client_id,doc_type,original_name,stored_name,file_size,status,created_at)
             VALUES (?,?,?,?,?, 'pending', NOW())",
            [$cid, substr($docType, 0, 60), $orig, $stored, $size]
        );
        \dbAffect("UPDATE crm_clients SET kyc_status='pending' WHERE id=? AND kyc_status IN ('none','rejected')", [$cid]);
        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'New KYC Document',?, '/admin/kyc',NOW())", ['A client uploaded a KYC document for review.']);
        Response::created(['status' => 'pending'], 'Document uploaded for review');
    }

    /** POST /v1/client/deposits/{id}/receipt  { filename, content_base64 } */
    public static function depositReceipt(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'receipt', 20, 300);
        $cid = $req->userId();
        $id  = (int)$req->param('id');
        $dep = \dbRow("SELECT id, status FROM crm_deposits WHERE id=? AND client_id=?", [$id, $cid]);
        if (!$dep) Response::notFound('Deposit not found');
        if ($dep->status !== 'pending') Response::error('Receipt can only be added to a pending deposit', 409);

        [$bytes, $ext, $orig, $size] = self::decode($req);
        $dir    = (defined('UPLOAD_DIR') ? UPLOAD_DIR : __DIR__ . '/../../../../uploads/') . 'receipts/';
        $stored = 'rcpt_' . $cid . '_' . $id . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        self::write($dir, $stored, $bytes);

        \dbAffect("UPDATE crm_deposits SET receipt_file=? WHERE id=? AND client_id=?", [$stored, $id, $cid]);
        Response::ok(['receipt' => $stored], null, 'Receipt attached');
    }
}
