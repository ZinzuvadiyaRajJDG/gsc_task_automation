<?php

namespace App\View\Components;

use Illuminate\Support\Facades\Cache;
use Illuminate\View\Component;

/** Inline Lucide SVG (resources/svg/<name>.svg). Decorative by default (aria-hidden). */
class Icon extends Component
{
    public function __construct(public string $name, public ?string $label = null) {}

    public function inner(): string
    {
        return Cache::store('array')->rememberForever('icon.'.$this->name, function () {
            $path = resource_path('svg/'.$this->name.'.svg');
            if (! is_file($path)) {
                return '';
            }
            $svg = file_get_contents($path);
            if (preg_match('#<svg[^>]*>(.*)</svg>#s', $svg, $m)) {
                return trim($m[1]);
            }

            return '';
        });
    }

    public function render()
    {
        return <<<'BLADE'
<svg {{ $attributes->class('icon') }} xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" @if($label) role="img" aria-label="{{ $label }}" @else aria-hidden="true" focusable="false" @endif>{!! $inner !!}</svg>
BLADE;
    }

    public function data(): array
    {
        return array_merge(parent::data(), ['inner' => $this->inner()]);
    }
}
