const crypto = require('crypto');

function requireIhcAuth(roles = ['admin', 'clerk']) {
  return (req, res, next) => {
    const secret = String(process.env.IHC_NODE_AUTH_SECRET || '');
    if (secret.length < 32) {
      return res.status(503).json({ success: false, message: 'Reminder service authentication is not configured.' });
    }

    const token = String(req.get('authorization') || '').replace(/^Bearer\s+/i, '');
    const [body, signature, extra] = token.split('.');
    if (!body || !signature || extra) {
      return res.status(401).json({ success: false, message: 'Authentication is required.' });
    }
    const expected = crypto.createHmac('sha256', secret).update(body).digest();
    let supplied;
    try {
      supplied = Buffer.from(signature.replace(/-/g, '+').replace(/_/g, '/'), 'base64');
    } catch {
      return res.status(401).json({ success: false, message: 'Invalid authentication token.' });
    }
    if (supplied.length !== expected.length || !crypto.timingSafeEqual(supplied, expected)) {
      return res.status(401).json({ success: false, message: 'Invalid authentication token.' });
    }

    let user;
    try {
      user = JSON.parse(Buffer.from(body.replace(/-/g, '+').replace(/_/g, '/'), 'base64').toString('utf8'));
    } catch {
      return res.status(401).json({ success: false, message: 'Invalid authentication token.' });
    }
    const now = Math.floor(Date.now() / 1000);
    if (!roles.includes(user.role) || !Number.isInteger(user.exp) || user.exp < now ||
        !Number.isInteger(user.iat) || user.iat > now + 30 || user.exp - user.iat > 300) {
      return res.status(401).json({ success: false, message: 'Authentication is required.' });
    }
    req.ihcUser = user;
    next();
  };
}

module.exports = requireIhcAuth;
