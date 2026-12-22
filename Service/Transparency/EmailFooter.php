<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Transparency;

use CommerceAgents\CommerceAgents;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use Thelia\Core\Translation\Translator;

/**
 * The line "written with the help of an AI" the code adds to every e-mail an agent wrote, whatever its content says.
 * It does not depend on any setting.
 */
final readonly class EmailFooter
{
    public const LINE = 'This message was written with the help of an AI.';

    public function __construct(
        private Translator $translator,
        private AssistantLocaleResolver $localeResolver,
    ) {
    }

    public function line(?string $locale = null): string
    {
        return $this->translator->trans(self::LINE, [], CommerceAgents::DOMAIN_NAME, $locale ?? $this->localeResolver->siteDefault());
    }

    public function appendToText(string $body, ?string $locale = null, ?string $unsubscribeUrl = null): string
    {
        $text = rtrim($body)."\n\n-- \n".$this->line($locale);

        return null === $unsubscribeUrl ? $text : $text."\n".$this->trans('Unsubscribe from these e-mails: %url%', ['%url%' => $unsubscribeUrl], $locale);
    }

    public function html(string $body, ?string $locale = null, ?string $unsubscribeUrl = null): string
    {
        $html = '<div>'.nl2br(self::escape(rtrim($body))).'</div>'
            .'<hr><p><small data-ai-footer="true">'.self::escape($this->line($locale)).'</small></p>';

        if (null === $unsubscribeUrl) {
            return $html;
        }

        return $html.'<p><small><a data-unsubscribe="true" href="'.self::escape($unsubscribeUrl).'">'
            .self::escape($this->trans('Unsubscribe from these e-mails', [], $locale)).'</a></small></p>';
    }

    /**
     * @param array<string, string> $parameters
     */
    private function trans(string $id, array $parameters, ?string $locale): string
    {
        return $this->translator->trans($id, $parameters, CommerceAgents::DOMAIN_NAME, $locale ?? $this->localeResolver->siteDefault());
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
