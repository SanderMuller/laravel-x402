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
    ->withIgnoredError(identifier: 'method.notFound', paths: ['tests/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'method.nonObject', paths: ['tests/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'staticMethod.dynamicCall', paths: ['tests/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'classConstant.internalClass', paths: ['tests/'], reportUnmatched: false)
    // Tests legitimately exercise `@internal` value objects (AssetEntry,
    // BotPatternConfig, PaymentIdentity) that the package marks internal
    // to discourage public-API growth. Allowing tests to construct, pass,
    // and read fields keeps the markers honest in src/ without forcing
    // awkward indirection in tests/.
    ->withIgnoredError(identifier: 'staticMethod.internalClass', paths: ['tests/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'property.internalClass', paths: ['tests/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'new.internalClass', paths: ['tests/'], reportUnmatched: false)
    ->withIgnoredError(identifier: 'return.internalClass', paths: ['tests/'], reportUnmatched: false)
    // pest-plugin-arch's ArchExpectation interface is marked @internal but
    // the fluent helpers (ignoring, etc.) are the user-facing API.
    ->withIgnoredError(identifier: 'method.internalInterface', paths: ['tests/Arch/'], reportUnmatched: false)
    ->build();
