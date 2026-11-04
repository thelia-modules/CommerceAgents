<?php

declare(strict_types=1);

namespace CommerceAgents\Service;

/**
 * What stops an assistant from working, in the order a merchant can fix it. The order is the one of the setup page
 * of the AI settings of Thelia, so the module and the page always name the same first problem.
 */
enum AiReadinessReason: string
{
    case GlobalOff = 'global_off';
    case SwitchedOff = 'switched_off';
    case NoConnection = 'no_connection';
    case NoModel = 'no_model';
    case ConnectionFailed = 'connection_failed';
    case NoBudget = 'no_budget';

    /**
     * Whether the assistant cannot work for a reason the merchant did not choose. An assistant the merchant switched
     * off is not "not working yet": it is off on purpose, so it is not counted among the ones to fix.
     */
    public function isBlocking(): bool
    {
        return self::SwitchedOff !== $this;
    }

    /**
     * The sentence for a merchant, as a key of the module catalogues. `%range%` is only in the one of NoModel.
     */
    public function message(): string
    {
        return match ($this) {
            self::GlobalOff => 'AI is turned off for the whole shop.',
            self::SwitchedOff => 'You switched this assistant off.',
            self::NoConnection => 'No connection to an AI service is set up yet.',
            self::NoModel => 'No model is chosen yet for the "%range%" range.',
            self::ConnectionFailed => 'The connection to the AI service failed its last test.',
            self::NoBudget => 'No monthly budget is set: visitors cannot use this assistant until it has one.',
        };
    }
}
