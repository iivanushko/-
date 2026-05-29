<?php

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

class MathExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('cos', 'cos'),
            new TwigFilter('sin', 'sin'),
            new TwigFilter('deg2rad', 'deg2rad'),
        ];
    }
}
