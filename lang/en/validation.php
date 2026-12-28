<?php

use App\Actions\Attachments\StoreAttachment;

/*
 * Only the lines TeamPM changes; Laravel merges this file over its own validation messages.
 *
 * Livewire checks every upload before the component sees it (config/livewire.php, temporary_file_upload.rules) and
 * validates the files under the attribute `files.*`, so its "max" message would otherwise read "The uploads.0 field
 * must not be greater than 25600 kilobytes."
 */

$maxMegabytes = intdiv(StoreAttachment::MAX_BYTES, 1024 * 1024);

return [

    'uploaded' => 'The file couldn’t be uploaded. Try again, and check that it’s '.$maxMegabytes.' MB or smaller.',

    'custom' => [
        'files.*' => [
            'max' => 'Each file must be '.$maxMegabytes.' MB or smaller.',
        ],
    ],

];
