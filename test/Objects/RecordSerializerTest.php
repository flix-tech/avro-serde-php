<?php

declare(strict_types=1);

namespace FlixTech\AvroSerializer\Test\Objects;

use FlixTech\AvroSerializer\Objects\Exceptions\AvroEncodingException;
use FlixTech\AvroSerializer\Objects\RecordSerializer;
use FlixTech\AvroSerializer\Test\AbstractFunctionalTestCase;
use FlixTech\SchemaRegistryApi\Exception\SchemaNotFoundException;
use FlixTech\SchemaRegistryApi\Exception\SchemaRegistryException;
use FlixTech\SchemaRegistryApi\Exception\SubjectNotFoundException;
use FlixTech\SchemaRegistryApi\Registry;
use GuzzleHttp\Promise\FulfilledPromise;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;

use function FlixTech\AvroSerializer\Common\memoize;

class RecordSerializerTest extends AbstractFunctionalTestCase
{
    private Registry|MockObject $registryMock;

    private RecordSerializer $recordSerializer;

    /**
     * @throws \AvroSchemaParseException
     * @throws \AvroIOException
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->registryMock = $this->getMockBuilder(Registry::class)->getMock();
        $this->recordSerializer = new RecordSerializer($this->registryMock);
    }

    protected function tearDown(): void
    {
        // Clear memoization between tests
        memoize();
    }

    /**
     * @throws SchemaRegistryException
     */
    #[Test]
    public function it_should_encode_a_record_with_schema_and_subject(): void
    {
        $this->registryMock
            ->expects($this->exactly(2))
            ->method('schemaId')
            ->willReturnOnConsecutiveCalls(self::SCHEMA_ID, new FulfilledPromise(self::SCHEMA_ID));

        $this->assertSame(
            self::HEX_BIN,
            \bin2hex($this->recordSerializer->encodeRecord('test', $this->avroSchema, self::TEST_RECORD))
        );

        // Second call to ensure memoized functions work as expected
        $this->assertSame(
            self::HEX_BIN,
            \bin2hex($this->recordSerializer->encodeRecord('test', $this->avroSchema, self::TEST_RECORD))
        );
    }

    /**
     * @throws SchemaRegistryException
     */
    #[Test]
    public function it_should_throw_encoding_exception_on_invalid_schema(): void
    {
        $this->expectException(AvroEncodingException::class);
        $this->expectExceptionCode(501);
        $this->registryMock
            ->expects($this->once())
            ->method('schemaId')
            ->with('test', $this->invalidSchema)
            ->willReturn(self::SCHEMA_ID);

        $this->recordSerializer->encodeRecord('test', $this->invalidSchema, self::TEST_RECORD);
    }

    /**
     * @throws SchemaRegistryException
     */
    #[Test]
    public function it_should_not_register_new_schemas_by_default(): void
    {
        $this->expectException(SchemaNotFoundException::class);
        $this->registryMock
            ->expects($this->once())
            ->method('schemaId')
            ->with('test', $this->avroSchema)
            ->willThrowException(new SchemaNotFoundException());

        $this->registryMock
            ->expects($this->never())
            ->method('register');

        $this->recordSerializer->encodeRecord('test', $this->avroSchema, self::TEST_RECORD);
    }

    /**
     * @throws SchemaRegistryException
     * @throws \AvroIOException
     */
    #[Test]
    public function it_should_register_new_schemas_when_configured(): void
    {
        $recordSerializer = new RecordSerializer($this->registryMock, ['register_missing_schemas' => true]);

        $this->registryMock
            ->expects($this->exactly(2))
            ->method('schemaId')
            ->with('test', $this->avroSchema)
            ->willThrowException(new SchemaNotFoundException());

        $this->registryMock
            ->expects($this->exactly(2))
            ->method('register')
            ->willReturn(self::SCHEMA_ID, new FulfilledPromise(self::SCHEMA_ID));

        $this->assertSame(
            self::HEX_BIN,
            \bin2hex($recordSerializer->encodeRecord('test', $this->avroSchema, self::TEST_RECORD))
        );

        // Second call to ensure memoized functions work as expected
        $this->assertSame(
            self::HEX_BIN,
            \bin2hex($recordSerializer->encodeRecord('test', $this->avroSchema, self::TEST_RECORD))
        );
    }

    /**
     * @throws SchemaRegistryException
     */
    #[Test]
    public function it_should_fail_when_the_subject_is_not_found(): void
    {
        $this->expectException(SubjectNotFoundException::class);
        $this->registryMock
            ->expects($this->once())
            ->method('schemaId')
            ->with('test', $this->avroSchema)
            ->willThrowException(new SubjectNotFoundException());

        $this->registryMock
            ->expects($this->never())
            ->method('register');

        $this->recordSerializer->encodeRecord('test', $this->avroSchema, self::TEST_RECORD);
    }

    /**
     * @throws SchemaRegistryException
     * @throws \AvroIOException
     */
    #[Test]
    public function it_should_register_new_subject_when_configured(): void
    {
        $recordSerializer = new RecordSerializer($this->registryMock, ['register_missing_subjects' => true]);

        $this->registryMock
            ->expects($this->exactly(2))
            ->method('schemaId')
            ->with('test', $this->avroSchema)
            ->willThrowException(new SubjectNotFoundException());

        $this->registryMock
            ->expects($this->exactly(2))
            ->method('register')
            ->willReturnOnConsecutiveCalls(self::SCHEMA_ID, new FulfilledPromise(self::SCHEMA_ID));

        $this->assertSame(
            self::HEX_BIN,
            \bin2hex($recordSerializer->encodeRecord('test', $this->avroSchema, self::TEST_RECORD))
        );

        // Second call to ensure memoized functions work as expected
        $this->assertSame(
            self::HEX_BIN,
            \bin2hex($recordSerializer->encodeRecord('test', $this->avroSchema, self::TEST_RECORD))
        );
    }

    /**
     * @throws SchemaRegistryException
     */
    #[Test]
    public function it_should_fail_when_the_subject_is_not_found_via_promise(): void
    {
        $this->expectException(SubjectNotFoundException::class);
        $this->registryMock
            ->expects($this->once())
            ->method('schemaId')
            ->with('test', $this->avroSchema)
            ->willReturn(new FulfilledPromise(new SubjectNotFoundException()));

        $this->registryMock
            ->expects($this->never())
            ->method('register');

        $this->recordSerializer->encodeRecord('test', $this->avroSchema, self::TEST_RECORD);
    }

    /**
     * @throws SchemaRegistryException
     */
    #[Test]
    public function it_should_fail_when_an_unexpected_exception_is_wrapped_in_a_promise(): void
    {
        $this->expectException(\LogicException::class);
        $this->registryMock
            ->expects($this->once())
            ->method('schemaId')
            ->with('test', $this->avroSchema)
            ->willThrowException(new \LogicException());

        $this->registryMock
            ->expects($this->never())
            ->method('register');

        $this->recordSerializer->encodeRecord('test', $this->avroSchema, self::TEST_RECORD);
    }

    /**
     * @throws SchemaRegistryException
     */
    #[Test]
    public function it_should_decode_wire_protocol_messages_correctly(): void
    {
        $this->registryMock
            ->expects($this->exactly(2))
            ->method('schemaForId')
            ->willReturnOnConsecutiveCalls($this->avroSchema, new FulfilledPromise($this->avroSchema));

        $this->assertSame(
            self::TEST_RECORD,
            $this->recordSerializer->decodeMessage(\hex2bin(self::HEX_BIN))
        );

        // Second call to ensure memoized functions work as expected
        $this->assertSame(
            self::TEST_RECORD,
            $this->recordSerializer->decodeMessage(\hex2bin(self::HEX_BIN))
        );
    }

    /**
     * @throws SchemaRegistryException
     */
    #[Test]
    public function it_should_decode_with_readers_schema(): void
    {
        $this->registryMock
            ->expects($this->exactly(2))
            ->method('schemaForId')
            ->willReturnOnConsecutiveCalls($this->avroSchema, new FulfilledPromise($this->avroSchema));

        $this->assertSame(
            self::READERS_TEST_RECORD,
            $this->recordSerializer->decodeMessage(\hex2bin(self::HEX_BIN), $this->readersSchema)
        );

        // Second call to ensure memoized functions work as expected
        $this->assertSame(
            self::READERS_TEST_RECORD,
            $this->recordSerializer->decodeMessage(\hex2bin(self::HEX_BIN), $this->readersSchema)
        );
    }

    /**
     * @throws SchemaRegistryException
     */
    #[Test]
    public function it_should_decode_with_a_supplied_datum_reader(): void
    {
        $reader = new class extends \AvroIODatumReader {
            public bool $used = false;

            public function read_data($writers_schema, $readers_schema, $decoder)
            {
                $this->used = true;

                return parent::read_data($writers_schema, $readers_schema, $decoder);
            }
        };

        $serializer = new RecordSerializer(
            $this->registryMock,
            [RecordSerializer::OPTION_DATUM_READER => $reader]
        );

        $this->registryMock
            ->expects($this->once())
            ->method('schemaForId')
            ->willReturn($this->avroSchema);

        $this->assertSame(
            self::TEST_RECORD,
            $serializer->decodeMessage(\hex2bin(self::HEX_BIN))
        );
        $this->assertTrue($reader->used);
    }

    /**
     * @throws SchemaRegistryException
     */
    #[Test]
    public function it_should_encode_with_a_supplied_datum_writer(): void
    {
        $writer = new class extends \AvroIODatumWriter {
            public bool $used = false;

            public function write_data($writers_schema, $datum, $encoder)
            {
                $this->used = true;

                return parent::write_data($writers_schema, $datum, $encoder);
            }
        };

        $serializer = new RecordSerializer(
            $this->registryMock,
            [RecordSerializer::OPTION_DATUM_WRITER => $writer]
        );

        $this->registryMock
            ->expects($this->once())
            ->method('schemaId')
            ->willReturn(self::SCHEMA_ID);

        $this->assertSame(
            self::HEX_BIN,
            \bin2hex($serializer->encodeRecord('test', $this->avroSchema, self::TEST_RECORD))
        );
        $this->assertTrue($writer->used);
    }

    #[Test]
    public function it_should_reject_a_datum_option_of_the_wrong_type(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "datum_reader" must be an instance of AvroIODatumReader');

        new RecordSerializer(
            $this->registryMock,
            [RecordSerializer::OPTION_DATUM_READER => new \stdClass()]
        );
    }
}
