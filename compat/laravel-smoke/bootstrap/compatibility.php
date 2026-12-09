<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Auth\User as AuthenticatableUser;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Scout\Searchable;
use Livewire\Component;

final class PamLaravelCompatibilityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $config = $this->app->make('config');
        if (!$config instanceof ConfigRepository) {
            throw new UnexpectedValueException('Laravel config repository is unavailable.');
        }
        $config->set('auth.guards.pam-token', [
            'driver' => 'pam-token',
            'provider' => null,
        ]);
        Auth::viaRequest(
            'pam-token',
            static fn (Request $request): ?Authenticatable => $request->bearerToken() === 'pam-secret'
                ? new GenericUser([
                    'id' => 42,
                    'name' => 'Pam Compatibility',
                    'email' => 'pam@example.test',
                    'password' => '',
                ])
                : null,
        );
        \Livewire\Livewire::component(
            'pam-laravel-compatibility',
            PamLaravelLivewireComponent::class,
        );
        Event::listen(
            PamLaravelInjectedEvent::class,
            PamLaravelInjectedListener::class,
        );
        // Shared at boot, so Inertia's response factory lives on the root
        // application that every request is cloned from.
        \Inertia\Inertia::share('app', 'pam-laravel-compatibility');
        // A prop object shared at boot: Inertia::scroll() keeps the value it
        // resolved and renders it again.
        \Inertia\Inertia::share('inbox', \Inertia\Inertia::scroll(
            static fn (): LengthAwarePaginator => new LengthAwarePaginator(
                [request()->hasSession() ? request()->session()->get('status', 'nothing') : 'nothing'],
                1,
                15,
            ),
        ));
        // A scroll() wrapped in another Inertia prop keeps its own copy too.
        \Inertia\Inertia::share('wrapped', \Inertia\Inertia::always(\Inertia\Inertia::scroll(
            static fn (): LengthAwarePaginator => new LengthAwarePaginator(
                [request()->hasSession() ? request()->session()->get('status', 'nothing') : 'nothing'],
                1,
                15,
            ),
        )));
        // A service made at boot that keeps the factory it was injected with.
        $this->app->singleton(PamLaravelToaster::class);
        $this->app->make(PamLaravelToaster::class);
        // Inertia's SSR gateway, made at boot; a middleware's $withoutSsr adds
        // to its exclusions on every request.
        \Inertia\Inertia::withoutSsr(['reports/*']);
    }
}

/** Shares a toast with the page being rendered through the factory it holds. */
final class PamLaravelToaster
{
    public function __construct(private readonly \Inertia\ResponseFactory $inertia)
    {
    }

    public function success(string $message): void
    {
        $this->inertia->share('toast', $message);
    }
}

/** Excludes paths from SSR, as Inertia documents. */
final class PamLaravelSsrMiddleware extends \Inertia\Middleware
{
    /** @var array<int, string> */
    protected $withoutSsr = ['admin/*'];
}

/**
 * Shares the visitor's flash message only when there is one, as an app's
 * HandleInertiaRequests does with flash, errors or the signed-in user.
 */
final class PamLaravelInertiaMiddleware extends \Inertia\Middleware
{
    /** @return array<array-key, mixed> */
    public function share(Request $request): array
    {
        $shared = parent::share($request);
        $status = $request->session()->get('status');
        if ($status !== null) {
            $shared['flash'] = $status;
        }

        return $shared;
    }
}

final class PamLaravelUser extends AuthenticatableUser
{
    use HasApiTokens;
    use Searchable;

    protected $table = 'users';

    /** @var list<string> */
    protected $fillable = ['name', 'email', 'password'];

    protected $hidden = ['password'];

    /** @return array{id: int, name: string, email: string} */
    public function toSearchableArray(): array
    {
        $id = $this->getKey();
        $name = $this->getAttribute('name');
        $email = $this->getAttribute('email');
        if (!is_int($id) || !is_string($name) || !is_string($email)) {
            throw new UnexpectedValueException('Compatibility user attributes are invalid.');
        }

        return [
            'id' => $id,
            'name' => $name,
            'email' => $email,
        ];
    }
}

final class PamLaravelLivewireComponent extends Component
{
    public int $count = 0;

    public function increment(): void
    {
        ++$this->count;
    }

    public function render(): string
    {
        return '<div id="pam-livewire">livewire-compatible:{{ $count }}</div>';
    }
}

final class PamLaravelCompatibilitySchema
{
    public static function ensure(): void
    {
        if (!Schema::hasTable('users')) {
            Schema::create('users', static function (\Illuminate\Database\Schema\Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('password');
                $table->rememberToken();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('personal_access_tokens')) {
            Schema::create(
                'personal_access_tokens',
                static function (\Illuminate\Database\Schema\Blueprint $table): void {
                    $table->id();
                    $table->morphs('tokenable');
                    $table->text('name');
                    $table->string('token', 64)->unique();
                    $table->text('abilities')->nullable();
                    $table->timestamp('last_used_at')->nullable();
                    $table->timestamp('expires_at')->nullable()->index();
                    $table->timestamps();
                },
            );
        }
    }
}

final class PamLaravelQueuedJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public readonly string $value,
    ) {
    }

    public function handle(): void
    {
        DB::table('pam_queue_results')->insert([
            'value' => $this->value,
            'created_at' => now()->toDateTimeString(),
        ]);
    }
}

final readonly class PamLaravelSyncJob
{
    public function __construct(
        public string $value,
    ) {
    }

    public function handle(): void
    {
        cache()->put('pam-sync-job', $this->value, 60);
    }
}

final readonly class PamLaravelRequestContext
{
    public function __construct(
        public string $value,
    ) {
    }
}

final readonly class PamLaravelInjectedEvent
{
}

/** Delivered to its listeners only once the transaction around it commits. */
final readonly class PamLaravelAfterCommitEvent implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $transaction,
    ) {
    }
}

final readonly class PamLaravelInjectedListener
{
    public function __construct(
        private PamLaravelRequestContext $context,
    ) {
    }

    public function handle(PamLaravelInjectedEvent $event): string
    {
        return $this->context->value;
    }
}

final readonly class PamLaravelInjectedSyncJob
{
    public function handle(PamLaravelRequestContext $context): string
    {
        return $context->value;
    }
}
