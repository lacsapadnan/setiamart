<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class DataTablesLoadedOnceTest extends TestCase
{
    /**
     * includes/script.blade.php makes DataTables escape cells by default. Loading jQuery or
     * DataTables again on a page resets that, and names could run scripts again.
     */
    public function test_pages_do_not_reload_jquery_or_datatables(): void
    {
        $reloading = [];
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../resources/views/pages', \FilesystemIterator::SKIP_DOTS));

        foreach ($views as $view) {
            if (preg_match('/<script[^>]+src=[^>]*(datatables\.bundle|plugins\.bundle|\/jquery-\d)/', file_get_contents($view->getPathname()))) {
                $reloading[] = $view->getFilename();
            }
        }

        $this->assertSame([], $reloading);
    }
}
