<?php

namespace Forumaker\ProfileCover;

use Illuminate\Support\Str;
use Intervention\Image\Interfaces\ImageInterface;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Flarum\User\User;
use Flarum\Settings\SettingsRepositoryInterface;
use Psr\Http\Message\UploadedFileInterface;

class CoverUploader
{
    protected Filesystem $coversDir;

    public function __construct(Factory $filesystem, protected SettingsRepositoryInterface $config)
    {
        $this->coversDir = $filesystem->disk('forumaker-profile-cover');
    }

    public function upload(User $user, ImageInterface $image, bool $gif = false, ?ImageInterface $original = null): void
    {
        $makeThumb = !$gif && $this->config->get('forumaker-profile-cover.thumbnails', 0) == 1;

        if ($image->width() > 2500) {
            $image->scale(2500);
        }

        $encodedImage = $gif ? $image->toGif() : $image->toWebp();
        $coverPath    = Str::random() . ($gif ? '.gif' : '.webp');

        if (!$this->coversDir->put($coverPath, $encodedImage)) {
            throw new \RuntimeException('Could not save profile cover');
        }

        $originalPath = self::originalPath($coverPath);
        try {
            if ($original !== null) {
                $original->scaleDown(width: 2500, height: 2500);
                $encodedOriginal = $gif ? $original->toGif() : $original->toWebp();
                if (!$this->coversDir->put($originalPath, $encodedOriginal)) {
                    throw new \RuntimeException('Could not save uncropped profile cover');
                }
            }

            if ($makeThumb) {
                // 1px floor: Image::scale(0) throws, and an admin clearing or
                // zeroing the setting would otherwise turn every upload into a
                // failed one (see the matching floor in
                // RecreateProfileCoverThumbnailsJob::handle()).
                $thumbWidth    = max(1, (int) $this->config->get('forumaker-profile-cover.thumbnail_width', 500));
                $thumbnail     = clone $image;
                $thumbnailPath = 'thumbnails/' . $coverPath;

                $thumbnail->scale($thumbWidth);
                $encodedThumbnail = $thumbnail->toWebp();

                if (!$this->coversDir->put($thumbnailPath, $encodedThumbnail)) {
                    throw new \RuntimeException('Could not save profile cover thumbnail');
                }
            }
        } catch (\Throwable $e) {
            $this->coversDir->delete([$coverPath, $originalPath, 'thumbnails/' . $coverPath]);
            throw $e;
        }

        $this->remove($user);
        $user->cover = $coverPath;
    }

    public function uploadGif(User $user, UploadedFileInterface $file): void
    {
        $coverPath = Str::random() . '.gif';

        $this->remove($user);
        $user->cover = $coverPath;

        $this->coversDir->put($coverPath, $file->getStream());
    }

    public static function originalPath(string $coverPath): string
    {
        return 'original-' . $coverPath;
    }

    public function remove(User $user): void
    {
        $coverPath = $user->cover;

        if (empty($coverPath)) {
            return;
        }

        $user->afterSave(function () use ($coverPath) {
            foreach ([$coverPath, 'thumbnails/' . $coverPath, self::originalPath($coverPath)] as $path) {
                if ($this->coversDir->exists($path)) {
                    $this->coversDir->delete($path);
                }
            }
        });

        $user->cover = null;
    }
}
