<?php

namespace XeMarket;

/**
 * Refused because of what apps need: `kind` unmet (the downloaded app needs things the plan didn't know about:
 * `details` = Needs::Unmet) or needed (removing an app others need: `details` = Installed::NeededBy). The page uses
 * `details` to ask; InstallWithNeeds() answers an unmet one by fetching those first.
 */
final class NeedsException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $kind, public readonly array $details)
    {
        parent::__construct($message);
    }
}
