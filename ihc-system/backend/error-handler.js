const crypto = require('crypto');

function requestId(req) {
  if (req && req.ihcRequestId) return req.ihcRequestId;
  const id = crypto.randomBytes(8).toString('hex');
  if (req) req.ihcRequestId = id;
  return id;
}

function logInternalError(code, req, error, context = {}) {
  const id = requestId(req);
  console.error('[IHC][request=' + id + '][code=' + code + ']', {
    method: req && req.method,
    path: req && req.originalUrl,
    context,
    error: error && error.stack ? error.stack : error,
  });
  return id;
}

function sendInternalError(res, req, code, safeMessage, error, status = 500, context = {}) {
  const id = logInternalError(code, req, error, context);
  return res.status(status).json({
    success: false,
    message: safeMessage,
    error: { code, message: safeMessage, requestId: id },
  });
}

function errorMiddleware(err, req, res, next) {
  if (res.headersSent) return next(err);
  return sendInternalError(res, req, 'INTERNAL_ERROR', 'An unexpected error occurred.', err);
}

module.exports = { requestId, logInternalError, sendInternalError, errorMiddleware };
