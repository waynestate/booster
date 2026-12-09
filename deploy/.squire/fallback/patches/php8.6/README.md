# PHP 8.6 patch for phpredis

On PHP 8.6.0's release day (2026-11-19), the latest phpredis release (6.3.0) did not compile against PHP 8.6. The
upstream project had already fixed this, but had not shipped a release with the fixes.

`redis-6.3.0-php86.patch` is the patch Remi Collet applies to the same release for his PHP 8.6 packages (remirepo). It only
contains commits cherry-picked from upstream phpredis (10 commits). It is the same file Citadel's `php-apache:8.6r1` image
applies, so the fallback base builds the same redis.

| File | Applies to | Source |
|---|---|---|
| `redis-6.3.0-php86.patch` | phpredis tag 6.3.0 (the GitHub tag archive) | https://git.remirepo.net/cgit/rpms/php/pecl/php-pecl-redis6.git/plain/php86.patch |

It applies to the GitHub tag archive, not to the pecl.php.net tarball. `.squire/base-fallback.Dockerfile` downloads that
archive, checks its SHA-256, applies the patch and builds the extension, and only on PHP 8.6 and later; earlier lines keep
`pecl install redis`.

Remove the patch, and build from the plain release again, in the first Squire release after phpredis publishes a release
that supports PHP 8.6.
