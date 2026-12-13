# API key error codes

The `error` property of `ApiKeyRejectionException` responses uses the
[fleet registry](https://github.com/qiick-io/app-ui/blob/v0.15.0/standards/error-codes.json).

| Code | HTTP status | Meaning |
| --- | --- | --- |
| `invalid_token` | 401 | The bearer credential is absent or unusable. |
| `insufficient_scope` | 403 | The key has no usable scopes or lacks the required scope. |
| `ip_not_allowed` | 403 | Frozen factory `ApiKeyRejectionException::ipNotAllowed()` for product-owned refusal paths. API key authentication returns the generic `401 invalid_token` on an IP denial. |
| `request_not_allowed` | 403 | The key's request restrictions deny the request. |
| `too_many_requests` | 429 | The key quota or failed-attempt limiter refused the request. |
| `service_unavailable` | 503 | An authentication dependency is unavailable. |

Version 0.3.0-beta.4 replaced `rate_limit_exceeded` with `too_many_requests`.
