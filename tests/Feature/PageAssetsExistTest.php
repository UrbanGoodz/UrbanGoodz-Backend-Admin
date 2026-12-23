<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** A page that points at a missing file shows a broken picture, loses its styling or stops its scripts. */
class PageAssetsExistTest extends TestCase
{
    public function test_every_picture_style_and_script_named_in_a_page_exists(): void
    {
        $missing = [];
        $files = Finder::create()->files()->name('*.blade.php')->in([resource_path('views'), base_path('Modules')]);

        foreach ($files as $file) {
            $view = preg_replace('/\{\{--.*?--\}\}|<!--.*?-->/s', '', $file->getContents());
            preg_match_all('~asset\(\s*[\'"]/?((?:public|assets|Modules)/[^\'"$?]+\.\w{2,5})~', $view, $matches);

            foreach (array_unique($matches[1]) as $path) {
                // Optional add-on, only loaded when it is installed.
                if (! str_starts_with($path, 'Modules/RideShare/') && ! is_file(base_path($path))) {
                    $missing[] = "{$path} in {$file->getRelativePathname()}";
                }
            }
        }

        $this->assertSame([], $missing);
    }

    public function test_the_slider_script_is_a_script(): void
    {
        $this->assertStringContainsString('Swiper=', file_get_contents(public_path('assets/admin/vendor/swiper/swiper-bundle.min.js')));
    }
}
