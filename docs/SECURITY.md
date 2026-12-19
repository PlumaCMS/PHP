# PHP Engine Security Notes

How this engine meets the Pluma CMS Security Specification (Draft 0.1, `spec/SECURITY-SPEC.md`
in the LWCMS spec project). The specification owns the rules; these notes do not change them.

| Rule | PHP approach |
| ---- | ------------ |
| IN-1 | Static check rejects `$_GET`, `$_POST`, `$_REQUEST`, `$_COOKIE` and `$_SERVER` outside the engine. |
| OUT-1 | Standard components render from declarative definitions, so the engine escapes. Native PHP templates are an escape hatch, with a static check that rejects unescaped `echo` (proposed). |
| PW-1 | `password_hash()` and `password_verify()`. |

The VelocityPHP LockDown component, including `GlobalSanitizer`, and the Meta component are not used.
