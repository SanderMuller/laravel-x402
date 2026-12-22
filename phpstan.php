<?php declare(strict_types=1);

use SanderMuller\PhpstanPreset\Preset;

return Preset::package()
    // Eloquent\Builder is the canonical return for query helpers; the
    // generic parameter (Builder<self>) lives in PHPDoc since PHP has
    // no native generic return syntax. typePerfect's "more specific"
    // demand is unsatisfiable for this case.
    ->withIgnoredError(identifier: 'typePerfect.narrowReturnObjectType', paths: ['src/Models/'], reportUnmatched: false)
    // Larastan resolves `make(Repository::class)` to the concrete config
    // repository, and narrow_param then wants that class as the parameter
    // type. A host can bind another implementation, so keep the contract.
    ->withIgnoredError(identifier: 'typePerfect.narrowPrivateClassMethodParamType', paths: ['src/Console/VerifyConfigCommand.php', 'src/X402ServiceProvider.php'])
    ->withIgnoredError(identifier: 'method.nonObject', paths: ['tests/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'staticMethod.dynamicCall', paths: ['tests/'], reportUnmatched: false)
    ->build();
