<?php

namespace App\Actions\Users;

use App\Actions\Attachments\StoreAttachment;
use App\Models\User;
use GdImage;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sets a user's profile photo. The upload is never stored as sent: it is decoded, turned upright, cropped to a centred
 * square and re-encoded as a small JPEG, which drops its metadata (such as the GPS position in a phone photo) and
 * anything a browser could run. Photos live on the private attachments disk under avatars/{user}/ and are served by
 * UserAvatarController.
 */
class UpdateAvatar
{
    /**
     * The disk that holds profile photos.
     */
    public const string DISK = StoreAttachment::DISK;

    /**
     * The width and height of the stored photo, in pixels.
     */
    public const int SIZE = 256;

    /**
     * The most pixels an upload may have, so decoding it can't exhaust memory (4096 × 4096, about 16.8 megapixels).
     */
    public const int MAX_PIXELS = 4096 * 4096;

    /**
     * The image types that may be uploaded.
     *
     * @var list<int>
     */
    private const array ACCEPTED_TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP];

    public function __construct(private Filesystems $filesystems) {}

    /**
     * Replace the user's photo with the uploaded image and delete the previous one.
     *
     * @throws ValidationException under "photo" when the file is not a JPEG, PNG, GIF or WebP image, or is too large
     */
    public function handle(User $user, UploadedFile $file): void
    {
        $contents = $this->encode($file);
        $disk = $this->filesystems->disk(self::DISK);
        $path = 'avatars/'.$user->getKey().'/'.Str::ulid().'.jpg';
        $previous = $user->avatar_path;

        $disk->put($path, $contents);

        $user->forceFill(['avatar_path' => $path])->save();

        if ($previous !== null) {
            $disk->delete($previous);
        }
    }

    /**
     * The upload as a square JPEG of SIZE pixels.
     *
     * @throws ValidationException
     */
    private function encode(UploadedFile $file): string
    {
        $path = (string) $file->getRealPath();
        $info = @getimagesize($path);

        if ($info === false || ! in_array($info[2], self::ACCEPTED_TYPES, true)) {
            throw ValidationException::withMessages(['photo' => __('Choose a JPEG, PNG, GIF or WebP image.')]);
        }

        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw ValidationException::withMessages(['photo' => __('Choose an image of 16 megapixels or less.')]);
        }

        $source = @imagecreatefromstring((string) file_get_contents($path));

        if ($source === false) {
            throw ValidationException::withMessages(['photo' => __('That image could not be read.')]);
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);

        $square = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagefill($square, 0, 0, (int) imagecolorallocate($square, 255, 255, 255));
        imagecopyresampled($square, $source, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), self::SIZE, self::SIZE, $side, $side);

        $square = $this->upright($square, $info[2] === IMAGETYPE_JPEG ? $this->orientation($path) : 1);

        ob_start();
        imagejpeg($square, null, 85);

        return (string) ob_get_clean();
    }

    /**
     * The EXIF orientation of a JPEG (1 to 8), or 1 when it has none.
     */
    private function orientation(string $path): int
    {
        $exif = function_exists('exif_read_data') ? @exif_read_data($path) : false;
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /**
     * Turn the square the way the camera meant it to be shown. A centred square crop commutes with flips and quarter
     * turns, so the orientation is applied after cropping, on the small image.
     */
    private function upright(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        if ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        $counterClockwise = match ($orientation) {
            3 => 180,
            6, 7 => 270,
            5, 8 => 90,
            default => 0,
        };

        return $counterClockwise === 0 ? $image : (imagerotate($image, $counterClockwise, 0) ?: $image);
    }
}
