<?php

declare(strict_types=1);

namespace FlixTech\AvroSerializer\Objects;

use FlixTech\SchemaRegistryApi\Exception\SchemaNotFoundException;
use FlixTech\SchemaRegistryApi\Exception\SchemaRegistryException;
use FlixTech\SchemaRegistryApi\Exception\SubjectNotFoundException;
use FlixTech\SchemaRegistryApi\Registry;
use GuzzleHttp\Promise\PromiseInterface;
use Widmogrod\Monad\Either\Either;

use const FlixTech\AvroSerializer\Common\get;
use const FlixTech\AvroSerializer\Protocol\PROTOCOL_ACCESSOR_AVRO;
use const FlixTech\AvroSerializer\Protocol\PROTOCOL_ACCESSOR_SCHEMA_ID;
use const FlixTech\AvroSerializer\Protocol\WIRE_FORMAT_PROTOCOL_VERSION;
use const Widmogrod\Functional\identity;
use const Widmogrod\Functional\reThrow;

use function FlixTech\AvroSerializer\Common\memoize;
use function FlixTech\AvroSerializer\Protocol\decode;
use function FlixTech\AvroSerializer\Protocol\encoder;
use function FlixTech\AvroSerializer\Protocol\validator;
use function FlixTech\AvroSerializer\Serialize\avroDatumReader;
use function FlixTech\AvroSerializer\Serialize\avroDatumWriter;
use function Widmogrod\Functional\curryN;
use function Widmogrod\Functional\valueOf;

class RecordSerializer
{
    public const OPTION_REGISTER_MISSING_SCHEMAS = 'register_missing_schemas';
    public const OPTION_REGISTER_MISSING_SUBJECTS = 'register_missing_subjects';
    public const OPTION_DATUM_READER = 'datum_reader';
    public const OPTION_DATUM_WRITER = 'datum_writer';

    protected Registry $registry;

    /**
     * @var callable
     */
    protected $datumWriterFactoryFunc;

    /**
     * @var callable
     */
    protected $datumReaderFactoryFunc;

    /**
     * @var callable
     */
    protected $protocolEncoderFactoryFunc;

    /**
     * @var callable
     */
    protected $schemaIdGetter;

    /**
     * @var callable
     */
    protected $avroBinaryGetter;

    protected bool $registerMissingSchemas;

    protected bool $registerNonExistingSubjects;

    /**
     * @var callable
     */
    protected $protocolValidatorFunc;

    /**
     * RecordSerializer constructor.
     *
     * @param array<string,mixed> $options accepts OPTION_DATUM_READER and
     *                                     OPTION_DATUM_WRITER to decode and encode with
     *                                     a subclass of the Avro datum reader/writer
     *
     * @throws \AvroIOException
     * @throws \InvalidArgumentException when a datum option is not of the expected type
     */
    public function __construct(Registry $registry, array $options = [])
    {
        $this->registry = $registry;

        $this->datumWriterFactoryFunc = avroDatumWriter(
            $this->datumOption($options, self::OPTION_DATUM_WRITER, \AvroIODatumWriter::class)
        );
        $this->datumReaderFactoryFunc = avroDatumReader(
            $this->datumOption($options, self::OPTION_DATUM_READER, \AvroIODatumReader::class)
        );

        $this->protocolEncoderFactoryFunc = encoder(WIRE_FORMAT_PROTOCOL_VERSION);
        $this->protocolValidatorFunc = validator(WIRE_FORMAT_PROTOCOL_VERSION);

        $get = curryN(2, get);

        $this->schemaIdGetter = $get(PROTOCOL_ACCESSOR_SCHEMA_ID);
        $this->avroBinaryGetter = $get(PROTOCOL_ACCESSOR_AVRO);

        $this->registerMissingSchemas = isset($options[self::OPTION_REGISTER_MISSING_SCHEMAS])
            && $options[self::OPTION_REGISTER_MISSING_SCHEMAS];

        $this->registerNonExistingSubjects = isset($options[self::OPTION_REGISTER_MISSING_SUBJECTS])
            && $options[self::OPTION_REGISTER_MISSING_SUBJECTS];
    }

    /**
     * @throws \Exception
     * @throws SchemaRegistryException
     */
    public function encodeRecord(string $subject, \AvroSchema $schema, mixed $record): string
    {
        $schemaId = $this->getSchemaIdForSchema($subject, $schema);
        $cachedWriter = memoize($this->datumWriterFactoryFunc, [$schema], 'writer_' . $schemaId);

        return $cachedWriter($record)
            ->bind(memoize($this->protocolEncoderFactoryFunc, [$schemaId], 'encoder_' . $schemaId))
            ->either(reThrow, identity);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \Exception
     * @throws SchemaRegistryException
     */
    public function decodeMessage(string $binaryMessage, ?\AvroSchema $readersSchema = null): mixed
    {
        $decoded = decode($binaryMessage);
        $schemaId = valueOf($decoded->bind($this->schemaIdGetter));
        /** @var \AvroSchema $writersSchema */
        $writersSchema = $this->extractValueFromRegistryResponse($this->registry->schemaForId($schemaId));
        $readersSchema = $readersSchema ?? $writersSchema;
        $cachedReader = memoize($this->datumReaderFactoryFunc, [$writersSchema], 'reader_' . $schemaId);

        /** @var \Widmogrod\Monad\Maybe\Maybe $validated */
        $validated = $decoded->bind($this->protocolValidatorFunc);

        /** @var Either $read */
        $read = $validated
            ->orElse(static function () { throw new \InvalidArgumentException('Could not validate message wire protocol.'); })
            ->bind($this->avroBinaryGetter)
            ->bind($cachedReader($readersSchema));

        return $read->either(reThrow, identity);
    }

    /**
     * Reads a datum reader/writer option, checking its type.
     *
     * @template T of object
     *
     * @param array<string,mixed> $options
     * @param class-string<T>     $expected
     *
     * @return T|null
     *
     * @throws \InvalidArgumentException when the option is set but of another type
     */
    private function datumOption(array $options, string $option, string $expected): ?object
    {
        $value = $options[$option] ?? null;

        if (null === $value) {
            return null;
        }

        if (!$value instanceof $expected) {
            throw new \InvalidArgumentException(\sprintf('Option "%s" must be an instance of %s, %s given.', $option, $expected, \get_debug_type($value)));
        }

        return $value;
    }

    /**
     * @throws \Exception
     * @throws SchemaRegistryException
     */
    private function getSchemaIdForSchema(string $subject, \AvroSchema $schema): int
    {
        try {
            $schemaId = $this->extractValueFromRegistryResponse($this->registry->schemaId($subject, $schema));
        } catch (SchemaRegistryException $e) {
            $this->handleSubjectOrSchemaNotFound($e);

            $schemaId = $this->extractValueFromRegistryResponse($this->registry->register($subject, $schema));
        }

        return $schemaId;
    }

    /**
     * @param PromiseInterface|\Exception|\Psr\Http\Message\ResponseInterface $response
     *
     * @throws \Exception
     */
    private function extractValueFromRegistryResponse(mixed $response): mixed
    {
        if ($response instanceof PromiseInterface) {
            $response = $response->wait();
        }

        if ($response instanceof \Exception) {
            throw $response;
        }

        return $response;
    }

    /**
     * @throws SchemaRegistryException
     */
    private function handleSubjectOrSchemaNotFound(SchemaRegistryException $e): void
    {
        switch (\get_class($e)) {
            case SchemaNotFoundException::class:
                if (!$this->registerMissingSchemas) {
                    throw $e;
                }

                break;
            case SubjectNotFoundException::class:
                if (!$this->registerNonExistingSubjects) {
                    throw $e;
                }

                break;
            default:
                // @codeCoverageIgnoreStart
                throw $e;
                // @codeCoverageIgnoreEnd
        }
    }
}
