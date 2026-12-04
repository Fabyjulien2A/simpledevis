<?php

namespace Tests\Support;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

trait IsolatesInvoiceLogoStorage
{
    protected function isolateInvoiceLogoStorage(): string
    {
        // Dompdf only reads local images inside its existing project chroot.
        $parent = realpath(base_path('tests'));
        if ($parent === false || $parent !== realpath(base_path()).DIRECTORY_SEPARATOR.'tests') {
            throw new RuntimeException('The test storage parent must be the project tests directory.');
        }

        $root = $parent.DIRECTORY_SEPARATOR.'.invoice-logo-test-'.bin2hex(random_bytes(16));
        if (! mkdir($root, 0700)) {
            throw new RuntimeException('Unable to create isolated invoice logo storage.');
        }

        $this->beforeApplicationDestroyed(static function () use ($root): void {
            clearstatcache(true, $root);
            $resolved = realpath($root);
            if ($resolved === false && ! file_exists($root) && ! is_link($root)) {
                return;
            }
            if ($resolved !== $root || is_link($root)) {
                throw new RuntimeException('Refusing to remove redirected invoice logo test storage.');
            }

            (new Filesystem)->deleteDirectory($root);
            clearstatcache(true, $root);
            if (file_exists($root)) {
                throw new RuntimeException('Unable to remove isolated invoice logo storage.');
            }
        });

        foreach (['public', 'invoice_logos'] as $disk) {
            Storage::set($disk, Storage::build([
                'driver' => 'local',
                'root' => $root.DIRECTORY_SEPARATOR.$disk,
                'throw' => config("filesystems.disks.{$disk}.throw", false),
            ]));
        }

        return $root;
    }
}
