'use strict';
// Lightweight HS256 JWT verifier — matches helpers/jwt.php exactly

const crypto = require('crypto');

const SECRET = process.env.MOBILE_JWT_SECRET || 'mJwT-s3cr3t-K3y-f0rexCRM-M0b1le-App-2026!';

function b64url(data) {
  return Buffer.from(data).toString('base64url');
}
function b64decode(str) {
  return Buffer.from(str, 'base64url').toString('utf8');
}

/**
 * Returns payload object or null if invalid/expired.
 */
function verifyToken(token) {
  if (!token || typeof token !== 'string') return null;
  const parts = token.split('.');
  if (parts.length !== 3) return null;

  const [header, payload, sig] = parts;
  const expected = b64url(
    crypto.createHmac('sha256', SECRET).update(`${header}.${payload}`).digest()
  );
  if (expected !== sig) return null;

  let data;
  try { data = JSON.parse(b64decode(payload)); } catch { return null; }
  if (!data || (data.exp && data.exp < Math.floor(Date.now() / 1000))) return null;
  return data;
}

module.exports = { verifyToken };
