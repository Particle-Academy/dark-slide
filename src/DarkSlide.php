<?php

declare(strict_types=1);

namespace DarkSlide;

use DarkSlide\Exceptions\SchemaException;
use DarkSlide\Schema\Validator;
use DarkSlide\Writer\PptxWriter;

/**
 * Top-level instance API for the Laravel facade + DI consumers. Static
 * methods on {@see Agent} are the preferred surface for agent-emitted
 * decks; this class exists so the Laravel facade can resolve a singleton
 * with familiar instance semantics.
 */
final class DarkSlide
{
    public const VERSION = '0.7.2';

    /**
     * @param  string|null  $tempDir  Optional override for the temp directory used while
     *                                assembling the PPTX archive. Defaults to
     *                                {@see sys_get_temp_dir()}. The Laravel
     *                                ServiceProvider passes a writable
     *                                `storage_path()` path so hosts where the
     *                                system temp isn't writable (e.g. PHP's
     *                                built-in dev server on some Windows
     *                                profiles) still work.
     * @param  bool  $allowHttpImages  When true, `http(s)://` image sources are
     *                                 fetched and embedded. Off by default —
     *                                 fetching remote URLs is a security boundary.
     * @param  bool|string|list<string>  $allowLocalImages  False by default. A trusted
     *                                                      folder or list confines resolved pictures;
     *                                                      true explicitly trusts all local folders.
     */
    public function __construct(private ?string $tempDir = null, private bool $allowHttpImages = false, private bool|string|array $allowLocalImages = false) {}

    /**
     * Validate a deck. See {@see Agent::validate()}.
     *
     * @param  array<string, mixed>  $deck
     * @return list<array{path: string, expected: string, got: string, value: mixed, hint: string}>
     */
    public function validate(array $deck): array
    {
        return Agent::validate($deck);
    }

    /**
     * Validate + repair. See {@see Agent::validateAndRepair()}.
     *
     * @param  array<string, mixed>  $deck
     * @return array{ok: bool, schema: array<string, mixed>, errors: list<array<string, mixed>>}
     */
    public function validateAndRepair(array $deck): array
    {
        return Agent::validateAndRepair($deck);
    }

    /**
     * Write a deck to disk. See {@see Agent::write()}.
     *
     * @param  array<string, mixed>  $deck
     * @param  array{allowLocalImages?: bool|string|list<string>}  $options  Overrides the constructor permission.
     * @return array{path: string, bytes: int, slides: int}
     */
    public function write(array $deck, string $path, array $options = []): array
    {
        $this->throwIfInvalid($deck);

        return (new PptxWriter($this->tempDir, $this->allowHttpImages, allowLocalImages: array_key_exists('allowLocalImages', $options) ? $options['allowLocalImages'] : $this->allowLocalImages))->write($deck, $path);
    }

    /**
     * Return the bytes. See {@see Agent::toBytes()}.
     *
     * @param  array<string, mixed>  $deck
     * @param  array{allowLocalImages?: bool|string|list<string>}  $options  Overrides the constructor permission.
     */
    public function toBytes(array $deck, array $options = []): string
    {
        $this->throwIfInvalid($deck);

        return (new PptxWriter($this->tempDir, $this->allowHttpImages, allowLocalImages: array_key_exists('allowLocalImages', $options) ? $options['allowLocalImages'] : $this->allowLocalImages))->toBytes($deck);
    }

    /**
     * @param  array<string, mixed>  $deck
     */
    private function throwIfInvalid(array $deck): void
    {
        $errors = (new Validator)->validate($deck);
        if (! empty($errors)) {
            throw new SchemaException(
                'Deck failed schema validation. Call validateAndRepair() for a recoverable form.',
                $errors,
            );
        }
    }

    /**
     * Read a PPTX file. See {@see Agent::read()}.
     *
     * @return array<string, mixed>
     */
    public function read(string $path): array
    {
        return Agent::read($path);
    }

    /**
     * Plain-text summary. See {@see Agent::describe()}.
     *
     * @param  array<string, mixed>  $deck
     */
    public function describe(array $deck): string
    {
        return Agent::describe($deck);
    }

    /**
     * JSON Schema export. See {@see Agent::jsonSchema()}.
     *
     * @return array<string, mixed>
     */
    public function jsonSchema(): array
    {
        return Agent::jsonSchema();
    }
}
