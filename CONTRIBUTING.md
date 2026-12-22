# Contributing to Laravel Smart OCR

Thanks for helping improve Laravel Smart OCR. Bug reports, new OCR drivers, docs fixes and tests are all welcome.

## Reporting bugs

Open an issue with the bug report template. Include your PHP and Laravel versions, the driver you used (`tesseract`, `google`, `aws`, ...) and the output of `php artisan smart-ocr:doctor`.

## Pull requests

1. Fork the repository and create a branch from `main`.
2. Install dependencies: `composer install`
3. Run the tests: `vendor/bin/phpunit --exclude-group live`
4. Format the code: `vendor/bin/pint`
5. Run static analysis: `vendor/bin/phpstan analyse`
6. Add a line to `CHANGELOG.md` and open the pull request.

Tests that call real cloud APIs belong in the `live` group so CI can skip them.

## Security

Please do not open public issues for security problems. See [SECURITY.md](SECURITY.md).
