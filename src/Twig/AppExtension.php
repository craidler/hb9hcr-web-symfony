<?php

namespace App\Twig;

use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\AsTwigFunction;
use Twig\Attribute\AsTwigFilter;

class AppExtension
{
    public function __construct(
        private RequestStack $requestStack,
    ) {}

    public function getMode(): ?string
    {
        return $this->requestStack->getCurrentRequest()?->query->get('qrz') ? 'qrz' : null;
    }

    #[AsTwigFunction('external', isSafe: ['html'])]
    public function external(string $url, string $text, string|null $class = null): string
    {
        return sprintf(
            '<a href="%s" target="_blank" rel="noopener noreferrer nofollow external"%s>%s</a>',
            htmlspecialchars($url, ENT_QUOTES, 'UTF-8'),
            $class ? ' class="' . $class . '"' : '',
            htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), 
        );
    }

    #[AsTwigFunction('internal')]
    public function internal(string $url): string
    {
        $qrz = $this->requestStack->getCurrentRequest()->query->get('qrz', false);

        return $url . ($qrz ? '?qrz=' . $qrz : '');
    }

    #[AsTwigFilter('lpad')]
    public function lpad(int $value, int $length, string $char = '0'): string
    {
        return sprintf('%' . $char . $length . 'd', $value);
    }

    #[AsTwigFilter('number')]
    public function number(float|int $value, int $decimals = 0): string
    {
        return number_format($value, $decimals, '.', '\'');
    }

    #[AsTwigFunction('singular')]
    public function singular(string $plural, int $value, string $character_mask = 's'): string
    {
        return 1 == $value ? rtrim($plural, $character_mask) : $plural;
    }
    
}