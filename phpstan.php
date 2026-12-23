<?php declare(strict_types=1);

use SanderMuller\PhpstanPreset\Preset;

return Preset::package()
    // Eloquent\Builder is the canonical return for query helpers; the
    // generic parameter (Builder<self>) lives in PHPDoc since PHP has
    // no native generic return syntax. typePerfect's "more specific"
    // demand is unsatisfiable for this case.
    ->withIgnoredError(identifier: 'typePerfect.narrowReturnObjectType', paths: ['src/Models/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'method.nonObject', paths: ['tests/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'staticMethod.dynamicCall', paths: ['tests/'], reportUnmatched: false)
    ->build();
