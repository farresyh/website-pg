<?php

namespace App\Services\Sandbox;

/** What a waiting test order does next, by the sweep or by an admin's click. */
enum SandboxStep: string
{
    /** Not sent yet, or held through a cutoff. */
    case Send = 'send';
    /** The supplier gives its final answer. */
    case Answer = 'answer';
    case Refund = 'refund';
}
