# PSR-4 classes, with our own autoloader for standard installs

Our earlier plugins use WordPress's `includes/class-*.php` files loaded by `require_once`. This one is PSR-4 (`AiMediaInspector\` → `src/`), as the spec asks, so Bedrock sites load it through Composer like any other package. A standard install receives the plugin without `vendor/`, so the main file registers a small PSR-4 autoloader (`src/autoload.php`) when Composer's has not already loaded the classes. PHPCS keeps the WordPress Coding Standards except the file-name rules that conflict with PSR-4.
