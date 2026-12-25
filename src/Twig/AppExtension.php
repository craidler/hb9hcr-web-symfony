<?php

namespace App\Twig;

use Twig\Attribute\AsTwigFunction;

class AppExtension
{
    #[AsTwigFunction('external', isSafe: ['html'])]
    public function external(string $url, string $text): string
    {
        return sprintf(
            '<a href="%s" target="_blank" rel="noopener noreferrer nofollow external">%s</a>',
            htmlspecialchars($url, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), 
        );
    }
}