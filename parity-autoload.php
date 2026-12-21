<?php

declare(strict_types=1);

// For `phpstan analyse --autoload-file`: makes parity.neon's registry loadable when the bridge is not
// a dependency of the analysed project. Only the bridge's own classes; PHPStan brings the rest.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MagoPhpstanBridge\\')) {
        $file = __DIR__.'/src/'.str_replace('\\', '/', substr($class, \strlen('MagoPhpstanBridge\\'))).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
