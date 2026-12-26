### Changed

- **Security guide.** The deployment checklist in `docs/security.md` says that the product must throttle its API routes itself: a request with a valid key that is refused for its scope, restrictions, perimeter, resources or binding is charged to neither the key's quota nor the failed-attempt limit.
