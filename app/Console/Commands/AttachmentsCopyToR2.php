<?php

namespace App\Console\Commands;

use App\Actions\Attachments\CheckR2;
use App\Actions\Attachments\CopyAttachmentsToR2;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('attachments:copy-to-r2
    {--check : Only test the bucket and its signed links; copy nothing}')]
#[Description('Test the Cloudflare R2 bucket, then copy this server\'s attachments and profile photos to it (repeatable)')]
class AttachmentsCopyToR2 extends Command
{
    public function handle(CheckR2 $checkR2, CopyAttachmentsToR2 $copyAttachments): int
    {
        $problem = $checkR2->handle();

        if ($problem !== null) {
            $this->components->error($problem);

            return self::FAILURE;
        }

        $this->components->info('R2 works: the test file was stored, opened through a signed link only, and deleted.');

        if ($this->option('check')) {
            return self::SUCCESS;
        }

        $bar = null;

        $result = $copyAttachments->handle(function (int $done, int $total) use (&$bar): void {
            $bar ??= $this->output->createProgressBar($total);
            $bar->setProgress($done);
        });

        $this->newLine(2);
        $this->components->twoColumnDetail('copied', number_format($result['copied']));
        $this->components->twoColumnDetail('already in R2', number_format($result['skipped']));

        if ($result['failed'] !== []) {
            $this->components->error(count($result['failed']).' could not be copied. Run this again to retry them.');
            $this->components->bulletList($result['failed']);

            return self::FAILURE;
        }

        $this->components->info(config('filesystems.disks.attachments.driver') === 's3'
            ? 'Everything is in R2, which is the disk in use.'
            : 'Everything is in R2. Set ATTACHMENTS_DISK=r2 to start using it.');

        return self::SUCCESS;
    }
}
