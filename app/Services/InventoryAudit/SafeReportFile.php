<?php

namespace App\Services\InventoryAudit;

final class SafeReportFile
{
    public static function write(string $path, string $contents, string $extension): void
    {
        $directory = dirname($path);
        $realDirectory = realpath($directory);

        if ($realDirectory === false || ! is_dir($realDirectory)) {
            throw new InvalidAuditScope('El directorio de --output no existe.');
        }
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== $extension) {
            throw new InvalidAuditScope("--output debe terminar en .{$extension}.");
        }
        $public = realpath(public_path());
        if ($public !== false && str_starts_with($realDirectory.DIRECTORY_SEPARATOR, $public.DIRECTORY_SEPARATOR)) {
            throw new InvalidAuditScope('--output no puede estar dentro de public/.');
        }

        $handle = @fopen($realDirectory.DIRECTORY_SEPARATOR.basename($path), 'x');
        if ($handle === false) {
            throw new InvalidAuditScope('--output ya existe o no se puede crear: no se sobrescriben informes.');
        }
        fwrite($handle, $contents);
        fclose($handle);
    }
}
