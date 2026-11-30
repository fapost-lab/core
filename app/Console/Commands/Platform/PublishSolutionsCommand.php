<?php

declare(strict_types=1);

namespace App\Console\Commands\Platform;

use App\Domains\Solution\Services\PublishedSolutionUi;
use App\Domains\Solution\Services\SolutionDiscoverer;
use App\Domains\Solution\Services\SolutionUiPublisher;
use Illuminate\Console\Command;

/**
 * Publishes the console UI of the installed Solutions and caches the catalog without a database, for building an image.
 *
 * `platform:update` publishes in its last phase, after the migrations, so an image build, which has no database, cannot
 * reach it. This command runs the same checks first (`platform:update --validate-only`: manifests, console UI, boot and
 * registries) and refuses on any of them; then it does what that last phase does with the files: copies each bundle to
 * `public/solutions/<id>/<hash>/` and writes the catalog cache. Nothing is migrated, so the installation still runs
 * `platform:update` once the image is deployed.
 */
final class PublishSolutionsCommand extends Command
{
    /** @var string */
    protected $signature = 'solutions:publish';

    /** @var string */
    protected $description = 'Validate the installed Solutions, publish their console UI and cache the catalog, without a database (for building an image)';

    public function handle(SolutionDiscoverer $discoverer, SolutionUiPublisher $publisher, PublishedSolutionUi $published): int
    {
        if (self::SUCCESS !== $this->call('platform:update', ['--validate-only' => true])) {
            $this->components->error('Nothing was published.');

            return self::FAILURE;
        }

        $all     = $discoverer->discoverAll();
        $bundles = $published->publishAndCache($publisher->check($all->solutions->valid)['sources'], $all);

        $this->components->info(sprintf('Console UI published (%d Solution(s)).', count($bundles)));
        $this->components->info('Solution catalog cached.');

        return self::SUCCESS;
    }
}
