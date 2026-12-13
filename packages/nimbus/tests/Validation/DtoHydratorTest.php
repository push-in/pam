<?php

declare(strict_types=1);

namespace Nimbus\Tests\Validation;

use Nimbus\App;
use Nimbus\Validation\Attributes\Field;
use Nimbus\Validation\DtoHydrator;
use Nimbus\Validation\FormRequest;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** push-in/pam-team#618: dto() used to drop validated fields without an error. */
#[CoversClass(DtoHydrator::class)]
#[CoversClass(FormRequest::class)]
final class DtoHydratorTest extends TestCase
{
    public function testFormRequestFillsPublicPropertiesOfAClassWithoutConstructor(): void
    {
        $app = new App(discoverPackages: false);
        $app->post('/dto', static fn (DtoProductRequest $request): array => (array) $request->dto(DtoProduct::class));

        self::assertSame(['name' => 'KB', 'price' => 12], $this->post($app, '/dto', '{"name":"KB","price":"12"}'));
    }

    public function testFormRequestMatchesSnakeCaseKeysToCamelCaseParameters(): void
    {
        $app = new App(discoverPackages: false);
        $app->post('/dto3', static fn (DtoInviteRequest $request): array => [
            'validated' => $request->validated(),
            'dto' => (array) $request->dto(DtoInvite::class),
        ]);

        self::assertSame(
            ['validated' => ['name' => 'KB', 'expires_in_days' => 7], 'dto' => ['name' => 'KB', 'expiresInDays' => 7]],
            $this->post($app, '/dto3', '{"name":"KB","expires_in_days":7}'),
        );
    }

    public function testTheExactKeyWinsOverTheSnakeCaseOne(): void
    {
        $dto = (new DtoHydrator())->hydrate(DtoInvite::class, ['name' => 'KB', 'expiresInDays' => 3, 'expires_in_days' => 9]);

        self::assertSame(3, $dto->expiresInDays);
    }

    public function testAParameterKeepsItsDefaultWhenNeitherKeyCame(): void
    {
        $dto = (new DtoHydrator())->hydrate(DtoInvite::class, ['name' => 'KB']);

        self::assertNull($dto->expiresInDays);
    }

    public function testAMissingRequiredParameterNamesTheKeysItLookedFor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'DTO ' . DtoSchedule::class . ' requires $startsAt, but the validated data has no startsAt or starts_at key.',
        );

        (new DtoHydrator())->hydrate(DtoSchedule::class, ['startsAtDay' => 'x']);
    }

    public function testFieldAttributeOnAPromotedParameterNamesTheKey(): void
    {
        $dto = (new DtoHydrator())->hydrate(DtoPrice::class, ['price_in_cents' => 1250, 'cents' => 1]);

        self::assertSame(1250, $dto->cents);
    }

    public function testPropertiesWithoutConstructorAreTypedSnakeMatchedAndKeepTheirDefaults(): void
    {
        $dto = (new DtoHydrator())->hydrate(DtoFilter::class, [
            'per_page' => '25',
            'status' => 'archived',
            'label' => 'from-field',
        ]);

        self::assertSame(25, $dto->perPage);
        self::assertSame(DtoStatus::Archived, $dto->status);
        self::assertSame('from-field', $dto->title);
        self::assertSame('asc', $dto->order);
        self::assertNull($dto->note);
        self::assertSame(0, DtoFilter::$instances, 'static properties are not filled');
    }

    public function testAClassWithAnEmptyConstructorRunsItAndGetsItsPropertiesFilled(): void
    {
        $dto = (new DtoHydrator())->hydrate(DtoWithEmptyConstructor::class, ['name' => 'KB']);

        self::assertTrue($dto->constructed);
        self::assertSame('KB', $dto->name);
    }

    public function testAMissingTypedPropertyWithoutDefaultIsRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'DTO ' . DtoFilter::class . ' requires $perPage, but the validated data has no perPage or per_page key.',
        );

        (new DtoHydrator())->hydrate(DtoFilter::class, ['status' => 'active']);
    }

    public function testReadonlyPropertiesWithoutConstructorAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('DTO ' . DtoReadonlyWithoutConstructor::class . ' has readonly property $name');

        (new DtoHydrator())->hydrate(DtoReadonlyWithoutConstructor::class, ['name' => 'KB']);
    }

    public function testAnEmptyConstructorKeepsTheReadonlyPropertyItInitialises(): void
    {
        $dto = (new DtoHydrator())->hydrate(DtoStamp::class, ['name' => 'KB', 'price' => 12]);

        self::assertSame('web', $dto->source);
        self::assertSame('KB', $dto->name);
    }

    public function testAReadonlyPropertyOfAnEmptyConstructorIsRefusedWhenTheDataHasItsKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('DTO ' . DtoStamp::class . ' has readonly property $source');

        (new DtoHydrator())->hydrate(DtoStamp::class, ['name' => 'KB', 'source' => 'api']);
    }

    public function testAReadonlyPropertyLeftUninitialisedByAnEmptyConstructorIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('DTO ' . DtoReadonlyLeftUnset::class . ' has readonly property $name');

        (new DtoHydrator())->hydrate(DtoReadonlyLeftUnset::class, []);
    }

    public function testAGetOnlyVirtualPropertyIsLeftAloneEvenWhenTheDataHasItsKey(): void
    {
        $dto = (new DtoHydrator())->hydrate(DtoComputed::class, ['name' => 'KB', 'label' => 'x']);

        self::assertSame('KB', $dto->name);
        self::assertSame('Product KB', $dto->label);
    }

    public function testAVirtualPropertyWithASetHookIsFilledThroughTheHook(): void
    {
        $dto = (new DtoHydrator())->hydrate(DtoTagged::class, ['tag_list' => 'a,b']);

        self::assertSame(['a', 'b'], $dto->tags);

        self::assertSame([], (new DtoHydrator())->hydrate(DtoTagged::class, [])->tags);
    }

    public function testANullableEnumParameterAcceptsNull(): void
    {
        $dto = (new DtoHydrator())->hydrate(DtoOptionalStatus::class, ['status' => null]);

        self::assertNull($dto->status);
    }

    /** @return array<array-key, mixed> */
    private function post(App $app, string $path, string $body): array
    {
        $response = $app->handle(
            new Request('POST', $path, [], ['content-type' => ['application/json']], $body),
            new Response(),
        )->export();
        self::assertSame(200, $response['status'], $response['body']);
        $decoded = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }
}

final class DtoProductRequest extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required|string', 'price' => 'required|integer|min:1'];
    }
}

final class DtoInviteRequest extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required|string', 'expires_in_days' => 'required|integer|max:30'];
    }
}

final class DtoProduct
{
    public string $name = '';
    public int $price = 0;
}

final readonly class DtoInvite
{
    public function __construct(public string $name, public ?int $expiresInDays = null)
    {
    }
}

final readonly class DtoSchedule
{
    public function __construct(public string $startsAt)
    {
    }
}

final readonly class DtoPrice
{
    public function __construct(#[Field('price_in_cents')] public int $cents)
    {
    }
}

enum DtoStatus: string
{
    case Active = 'active';
    case Archived = 'archived';
}

final class DtoFilter
{
    public static int $instances = 0;
    public int $perPage;
    public DtoStatus $status = DtoStatus::Active;
    #[Field('label')]
    public string $title = '';
    public string $order = 'asc';
    public ?string $note;
}

final class DtoWithEmptyConstructor
{
    public bool $constructed = false;
    public string $name = '';

    public function __construct()
    {
        $this->constructed = true;
    }
}

/** Without a constructor nothing could ever set a readonly property from the data. */
final class DtoReadonlyWithoutConstructor
{
    /** @phpstan-ignore property.uninitializedReadonly (the case under test) */
    public readonly string $name;
}

/** pam-team#618 QA: an empty constructor that initialises a readonly property worked on 0.8.12. */
final class DtoStamp
{
    public readonly string $source;
    public string $name = '';

    public function __construct()
    {
        $this->source = 'web';
    }
}

final class DtoReadonlyLeftUnset
{
    /** @phpstan-ignore property.uninitializedReadonly (the case under test) */
    public readonly string $name;
    public bool $constructed = false;

    public function __construct()
    {
        $this->constructed = true;
    }
}

final class DtoComputed
{
    public string $name = '';
    public string $label {
        get => 'Product ' . $this->name;
    }
}

final class DtoTagged
{
    /** @var list<string> */
    public array $tags = [];
    public string $tagList {
        set (string $value) {
            $this->tags = explode(',', $value);
        }
    }
}

final readonly class DtoOptionalStatus
{
    public function __construct(public ?DtoStatus $status)
    {
    }
}
