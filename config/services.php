<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
        'inbound' => [
            'username' => env('POSTMARK_INBOUND_USERNAME'),
            'password' => env('POSTMARK_INBOUND_PASSWORD'),
            'max_attachment_bytes' => (int) env('POSTMARK_INBOUND_MAX_ATTACHMENT_BYTES', 20 * 1024 * 1024),
            /*
             * Off: reject replies only when the receiving server reports an explicit SPF, DKIM or DMARC failure.
             * On: also require dmarc=pass or a DKIM pass aligned with the From domain (see ProcessInboundEmail).
             */
            'require_sender_authentication' => (bool) env('POSTMARK_INBOUND_REQUIRE_SENDER_AUTH', false),
        ],
        'reply' => [
            'domain' => env('REPLY_DOMAIN', 'reply.teampm.test'),
            'current_key_version' => (int) env('REPLY_KEY_VERSION', 1),
            /*
             * Versioned HMAC keys for signed reply addresses. Add a new version to rotate;
             * keep old versions configured until mail signed with them should stop working.
             */
            'keys' => array_filter([
                1 => env('REPLY_KEY_V1') ?: env('APP_KEY'),
                2 => env('REPLY_KEY_V2'),
            ]),
        ],
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
     * One-off Teamwork import (teamwork:fetch). The token authenticates with HTTP basic auth. Everything fetched is
     * staged under the path, which git ignores: it holds personal data and whatever secrets people pasted into comments.
     */
    'teamwork' => [
        'site' => env('TEAMWORK_SITE'),
        'token' => env('TEAMWORK_API_TOKEN'),
        'path' => env('TEAMWORK_STAGING_PATH', storage_path('app/teamwork')),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
