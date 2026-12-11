# Serializer callback development and verification

## Dependency target

This package targets PHP 8.5.13+, Interceptor 4, DI 6, Config 4, and Symfony Serializer 8.1+. The tracked Composer manifest expresses these semantic dependency ranges.

The verified source integration uses Interceptor's `spec/attribute-callbacks-2026-11-26` branch and DI [`e4f19ab9a9f6bd18da85fc52c8d478433a32baec`](https://github.com/componenta/di/commit/e4f19ab9a9f6bd18da85fc52c8d478433a32baec), whose Config 4 compatibility change resolves the previous dependency conflict. Composer selected Config 4.0.0, Reflection 3.0.0, Scope 1.0.0, Validation 3.1.0, and Symfony Serializer 8.1.12.

## Verify from a clean checkout

Run from the package checkout with PHP 8.5.13+ and Composer.

```sh
composer validate --strict
composer update --no-interaction --prefer-dist
composer test
composer analyse
```

CI uses the published dependency releases on PHP 8.5.13 and the latest 8.5 patch.

## Observed verification

On PHP 8.5.13 and Composer 2.11.2:

- The 15 new callback cases failed on the missing capability and passed after implementation, including real native attribute/DI integration.
- The complete package suite passed: 21 tests, 47 assertions.
- PHPStan at maximum level passed for production code and public consumers with concrete data callback types. The consumer first reproduced three incompatible PHPDoc diagnostics, then passed after the documentation was aligned with native invocation.
- Existing static context, parameter mapping, named parameter resolution, and return wrappers remain covered.

The new cases verify callback timing, selected data identity, override precedence, shallow merging, explicit null, invalid results, failure identity, by-reference reassignment isolation, shared nested objects, original entry context, independent repeated invocations, null reflection, native argument failures, and a private static first-class callback executed through DI 6 and Symfony Serializer.

### Follow-up verification

The pinned DI source includes the latest main assembly-completion guard. Five targeted negative controls independently skipped the factory, reversed override priority, accepted integer context keys, allowed callback reassignment to replace selected data, and omitted return-wrapper data selection. Existing public tests detected all five violations; unmodified controls passed.

Two Fibers invoked the same interceptor and resumed in reverse order. Each serialization retained its own data and invocation context. A native DI pipeline combining `After` and `Serialize` also released all observed request, target, and context objects after repeated calls; metadata caching did not retain them.

The change retains existing maps and return wrappers. `contextFactory` executes after their context/data selection and has final override priority. Its parameters are explicit native arguments; service suffix injection is outside this contract.
