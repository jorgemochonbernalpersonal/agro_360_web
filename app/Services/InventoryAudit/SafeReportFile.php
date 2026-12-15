<?php

namespace App\Services\InventoryAudit;

/**
 * Writes a report so that a half-written file is never mistaken for a finished one and an
 * existing file is never replaced: the content goes to a hidden temporary file first and is
 * published under its final name with link(), which fails if that name already exists.
 * Limits: permissions (0600) only take effect on POSIX systems; on Windows the folder ACLs apply.
 */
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

        $final = $realDirectory.DIRECTORY_SEPARATOR.basename($path);
        $temporary = $realDirectory.DIRECTORY_SEPARATOR.'.'.basename($path).'.'.bin2hex(random_bytes(6)).'.partial';
        $handle = @fopen($temporary, 'x');
        if ($handle === false) {
            throw new InvalidAuditScope('--output no se puede crear en ese directorio.');
        }
        @chmod($temporary, 0600);

        try {
            $written = fwrite($handle, $contents);
            if ($written !== strlen($contents) || ! fflush($handle)) {
                throw new InvalidAuditScope('No se pudo escribir el informe completo.');
            }
            fclose($handle);
            if (! @link($temporary, $final)) {
                throw new InvalidAuditScope('--output ya existe o no se puede crear: no se sobrescriben informes.');
            }
        } finally {
            is_resource($handle) && fclose($handle);
            @unlink($temporary);
        }
    }
}
