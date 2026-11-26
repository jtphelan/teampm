<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

class PostmarkInboundController extends Controller
{
    /**
     * Receive an inbound email from Postmark.
     *
     * Stream E adds the basic-auth middleware, stores the payload keyed on its MessageID and queues its processing.
     */
    public function __invoke(): Response
    {
        return response()->noContent();
    }
}
