<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ProfilePhotoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('attachments');
    }

    public function test_an_uploaded_photo_is_saved_as_a_256_pixel_square_jpeg(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test('pages::settings.profile')
            ->set('photo', UploadedFile::fake()->image('me.png', 640, 480))
            ->assertHasNoErrors()
            ->assertSet('photo', null);

        $path = $user->refresh()->avatar_path;
        $this->assertStringStartsWith("avatars/{$user->id}/", (string) $path);
        Storage::disk('attachments')->assertExists((string) $path);
        $size = getimagesizefromstring((string) Storage::disk('attachments')->get((string) $path));
        $this->assertSame([256, 256, IMAGETYPE_JPEG], [$size[0], $size[1], $size[2]]);
    }

    public function test_a_new_photo_replaces_and_deletes_the_previous_one(): void
    {
        $user = User::factory()->create();
        $profile = Livewire::actingAs($user)->test('pages::settings.profile')
            ->set('photo', UploadedFile::fake()->image('first.jpg', 300, 300));
        $first = (string) $user->refresh()->avatar_path;

        $profile->set('photo', UploadedFile::fake()->image('second.jpg', 300, 300));

        $second = (string) $user->refresh()->avatar_path;
        $this->assertNotSame($first, $second);
        Storage::disk('attachments')->assertMissing($first);
        Storage::disk('attachments')->assertExists($second);
    }

    public function test_a_photo_is_turned_upright_from_its_exif_orientation(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test('pages::settings.profile')
            ->set('photo', $this->redOnTopJpegRotatedForDisplay());

        $stored = imagecreatefromstring((string) Storage::disk('attachments')->get((string) $user->refresh()->avatar_path));
        $this->assertSame('red', $this->dominantColour($stored, 240, 128), 'The red top should end up on the right.');
        $this->assertSame('blue', $this->dominantColour($stored, 16, 128), 'The blue bottom should end up on the left.');
    }

    public function test_a_file_that_is_not_an_image_is_refused(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test('pages::settings.profile')
            ->set('photo', UploadedFile::fake()->createWithContent('me.png', 'not an image'))
            ->assertHasErrors(['photo' => 'Choose a JPEG, PNG, GIF or WebP image.']);

        $this->assertNull($user->refresh()->avatar_path);
        $this->assertSame([], Storage::disk('attachments')->allFiles());
    }

    public function test_an_image_over_16_megapixels_is_refused_without_being_decoded(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test('pages::settings.profile')
            ->set('photo', UploadedFile::fake()->createWithContent('huge.png', $this->pngHeader(5000, 5000)))
            ->assertHasErrors(['photo' => 'Choose an image of 16 megapixels or less.']);

        $this->assertNull($user->refresh()->avatar_path);
        $this->assertSame([], Storage::disk('attachments')->allFiles());
    }

    public function test_removing_the_photo_deletes_it(): void
    {
        $user = User::factory()->create();
        $profile = Livewire::actingAs($user)->test('pages::settings.profile')
            ->set('photo', UploadedFile::fake()->image('me.jpg', 300, 300))
            ->assertSeeHtml('data-test="remove-photo-button"');
        $path = (string) $user->refresh()->avatar_path;

        $profile->call('removePhoto');

        $this->assertNull($user->refresh()->avatar_path);
        Storage::disk('attachments')->assertMissing($path);
        $profile->assertDontSeeHtml('data-test="remove-photo-button"');
    }

    /**
     * A 64 × 64 JPEG whose top half is red and bottom half blue, tagged with EXIF orientation 6 ("rotate 90° clockwise
     * to display"), the way a phone held upright saves a photo.
     */
    private function redOnTopJpegRotatedForDisplay(): UploadedFile
    {
        $image = imagecreatetruecolor(64, 64);
        imagefilledrectangle($image, 0, 0, 63, 31, (int) imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, 0, 32, 63, 63, (int) imagecolorallocate($image, 0, 0, 255));
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = (string) ob_get_clean();

        $tiff = 'II'.pack('v', 42).pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, 6, 0).pack('V', 0);
        $exif = "Exif\0\0".$tiff;
        $app1 = "\xFF\xE1".pack('n', strlen($exif) + 2).$exif;

        return UploadedFile::fake()->createWithContent('upright.jpg', substr($jpeg, 0, 2).$app1.substr($jpeg, 2));
    }

    /**
     * The start of a PNG that claims the given size, with no pixel data.
     */
    private function pngHeader(int $width, int $height): string
    {
        $ihdr = pack('NN', $width, $height)."\x08\x02\x00\x00\x00";

        return "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr));
    }

    private function dominantColour(\GdImage $image, int $x, int $y): string
    {
        $rgb = imagecolorat($image, $x, $y);

        return (($rgb >> 16) & 0xFF) > ($rgb & 0xFF) ? 'red' : 'blue';
    }
}
