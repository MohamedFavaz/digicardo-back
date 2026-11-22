<?php

namespace Tests\Unit\Services;

use App\Services\MediaService;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Uploads are saved under the extension of their real image type (a ".jfif" is a JPEG). */
class MediaImageExtensionTest extends TestCase
{
    public function test_jfif_and_renamed_files_get_their_real_extension(): void
    {
        $this->assertSame('jpg', MediaService::imageExtension(UploadedFile::fake()->image('cover.jfif')->mimeType('image/jpeg')));
        $this->assertSame('jpg', MediaService::imageExtension(UploadedFile::fake()->image('photo.jpeg')));
        $this->assertSame('png', MediaService::imageExtension(UploadedFile::fake()->image('logo.png')));
        // A PNG that was renamed to .jpg is saved as .png.
        $png = UploadedFile::fake()->image('renamed.png');
        $renamed = new UploadedFile($png->getPathname(), 'renamed.jpg', null, null, true);
        $this->assertSame('png', MediaService::imageExtension($renamed));
    }
}
