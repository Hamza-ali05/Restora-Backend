<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Concerns\BelongsToTenant;
use App\Models\SupportMessage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

class BelongsToTenantTraitTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Models that may expose tenant_id without BelongsToTenant (optional / platform-owned rows).
     *
     * @var list<class-string>
     */
    protected array $allowWithoutTrait = [
        SupportMessage::class,
        // Platform + tenant activity; nullable tenant_id and no global scope.
        ActivityLog::class,
    ];

    public function test_models_with_tenant_id_column_use_belongs_to_tenant_trait(): void
    {
        $modelFiles = File::files(app_path('Models'));
        $missing = [];

        foreach ($modelFiles as $file) {
            $class = 'App\\Models\\'.$file->getFilenameWithoutExtension();

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || $reflection->isTrait() || $reflection->isInterface()) {
                continue;
            }

            if (! $reflection->isSubclassOf(Model::class)
                && ! $reflection->isSubclassOf(User::class)) {
                continue;
            }

            /** @var Model $model */
            $model = $reflection->newInstanceWithoutConstructor();
            $table = $model->getTable();

            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }

            if (in_array($class, $this->allowWithoutTrait, true)) {
                continue;
            }

            $traits = class_uses_recursive($class);

            if (! isset($traits[BelongsToTenant::class])) {
                $missing[] = $class;
            }
        }

        $this->assertSame(
            [],
            $missing,
            'Models with a tenant_id column must use BelongsToTenant: '.implode(', ', $missing)
        );
    }
}
