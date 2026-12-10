<?php

namespace Tahadudhiya\AssetMonitor\Tests\_support;

use Craft;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Assets as AssetsField;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\fs\Local;
use craft\helpers\App;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Volume;
use craft\queue\Queue;
use PHPUnit\Framework\Assert;
use Tahadudhiya\AssetMonitor\AssetMonitor;
use yii\base\Event;
use yii\db\Transaction;
use yii\queue\JobInterface;
use yii\queue\PushEvent;
use yii\web\Response;

/**
 * Real Craft content for Asset Monitor's integration tests: two volumes with public URLs
 * (`/am-test-a/`, `/am-test-b/`) on temporary directories, a private backup filesystem, a section
 * whose entries relate assets through an Assets field, a Matrix field, a plain text field for
 * rich-text-like content, a global set, and a template directory.
 *
 * Everything is created inside one transaction rolled back afterwards; each test runs in a
 * savepoint; project config is never written to YAML; files go to temporary directories that are
 * removed. Pushed jobs are caught and run in the test (the host's queue is never run).
 */
trait AssetMonitorFixture
{
    protected const ASSETS = 'amTestAssets';
    protected const BODY = 'amTestBody';
    protected const BLOCKS = 'amTestBlocks';
    protected const BLOCK_TYPE = 'amTestBlock';

    private static Transaction $transaction;
    protected static string $root;
    protected static string $templates;
    protected static Volume $volumeA;
    protected static Volume $volumeB;
    protected static Section $section;
    protected static EntryType $entryType;
    protected static GlobalSet $globals;
    protected static int $primarySiteId;

    /** @var array<string, mixed> */
    private static array $savedSettings = [];

    private ?Transaction $savepoint = null;

    /** @var list<JobInterface> */
    protected array $pushed = [];

    /** @var array<string, object> */
    private array $consoleComponents = [];

    public static function setUpBeforeClass(): void
    {
        if (!AssetMonitor::getInstance() instanceof AssetMonitor) {
            Assert::fail('Asset Monitor must be installed and enabled in the host project.');
        }

        ProjectConfigSandbox::open();
        Craft::$app->getFormatter();
        self::$transaction = Craft::$app->getDb()->beginTransaction();
        self::$primarySiteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
        self::$root = sys_get_temp_dir() . '/asset-monitor-test-' . bin2hex(random_bytes(6));
        // Inside the project (source scanning never leaves it), in Craft's runtime folder.
        self::$templates = Craft::getAlias('@storage') . '/runtime/asset-monitor-test-templates-' . bin2hex(random_bytes(4));
        FileHelper::createDirectory(self::$templates);

        $fields = Craft::$app->getFields();
        self::$volumeA = self::createVolume('amTestA', '/am-test-a');
        self::$volumeB = self::createVolume('amTestB', '/am-test-b');

        $backupFs = new Local(['name' => 'amTestBackups', 'handle' => 'amTestBackups', 'path' => self::$root . '/backups', 'hasUrls' => false]);
        FileHelper::createDirectory(self::$root . '/backups');
        Assert::assertTrue(Craft::$app->getFs()->saveFilesystem($backupFs), Json::encode($backupFs->getErrors()));

        $assets = $fields->createField(['type' => AssetsField::class, 'name' => 'AM assets', 'handle' => self::ASSETS]);
        Assert::assertTrue($fields->saveField($assets), Json::encode($assets->getErrors()));
        $body = $fields->createField(['type' => PlainText::class, 'name' => 'AM body', 'handle' => self::BODY, 'multiline' => true]);
        Assert::assertTrue($fields->saveField($body), Json::encode($body->getErrors()));

        $blockType = new EntryType(['name' => 'AM block', 'handle' => self::BLOCK_TYPE, 'hasTitleField' => false, 'titleFormat' => 'Block']);
        $blockType->setFieldLayout(self::layout(Entry::class, [new CustomField($assets)]));
        Assert::assertTrue(Craft::$app->getEntries()->saveEntryType($blockType), Json::encode($blockType->getErrors()));
        $blocks = $fields->createField(['type' => Matrix::class, 'name' => 'AM blocks', 'handle' => self::BLOCKS, 'entryTypes' => [$blockType]]);
        Assert::assertTrue($fields->saveField($blocks), Json::encode($blocks->getErrors()));

        self::$entryType = new EntryType(['name' => 'AM page', 'handle' => 'amTestPage']);
        self::$entryType->setFieldLayout(self::layout(Entry::class, [new EntryTitleField(), new CustomField($assets), new CustomField($body), new CustomField($blocks)]));
        Assert::assertTrue(Craft::$app->getEntries()->saveEntryType(self::$entryType), Json::encode(self::$entryType->getErrors()));

        $siteSettings = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $siteSettings[$site->id] = new Section_SiteSettings(['siteId' => $site->id, 'hasUrls' => false]);
        }

        self::$section = new Section(['name' => 'AM pages', 'handle' => 'amTestPages', 'type' => Section::TYPE_CHANNEL, 'siteSettings' => $siteSettings, 'enableVersioning' => true]);
        self::$section->setEntryTypes([self::$entryType]);
        Assert::assertTrue(Craft::$app->getEntries()->saveSection(self::$section), Json::encode(self::$section->getErrors()));

        self::$globals = new GlobalSet(['name' => 'AM globals', 'handle' => 'amTestGlobals']);
        self::$globals->setFieldLayout(self::layout(GlobalSet::class, [new CustomField($assets)]));
        Assert::assertTrue(Craft::$app->getGlobals()->saveSet(self::$globals), Json::encode(self::$globals->getErrors()));

        $settings = AssetMonitor::getInstance()->getSettings();
        self::$savedSettings = $settings->getAttributes();
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$transaction) && self::$transaction->getIsActive()) {
            self::$transaction->rollBack();
        }

        AssetMonitor::getInstance()->getSettings()->setAttributes(self::$savedSettings, false);
        ProjectConfigSandbox::close();

        $components = Craft::$app->getComponents();

        foreach (['fields', 'entries', 'volumes', 'fs', 'globals', 'elements'] as $id) {
            Craft::$app->set($id, $components[$id]);
        }

        foreach ([self::$root ?? null, self::$templates ?? null] as $dir) {
            if ($dir !== null && is_dir($dir)) {
                FileHelper::removeDirectory($dir);
            }
        }
    }

    protected function setUp(): void
    {
        $this->savepoint = Craft::$app->getDb()->beginTransaction();
        $this->pushed = [];
        Event::on(Queue::class, Queue::EVENT_AFTER_PUSH, [$this, 'catchJob']);

        // Only the test volumes, the test templates, the test backups; settings back to known values.
        $settings = AssetMonitor::getInstance()->getSettings();
        $settings->setAttributes(self::$savedSettings, false);
        $settings->volumes = [self::$volumeA->handle, self::$volumeB->handle];
        $settings->excludedVolumes = [];
        $settings->excludedFolders = [];
        $settings->sourcePaths = [self::$templates];
        $settings->excludedSourcePaths = [];
        $settings->backupFs = 'amTestBackups';
        $settings->minAssetAgeDays = 1;
        $settings->maxScanAgeHours = 24;
        $settings->scanBatchSize = 10;
        $settings->contentBatchSize = 50;
        $settings->retryLimit = 1;
        $settings->frontendScanEnabled = false;
        $settings->reportRecipients = [];
        $settings->cleanupEnabled = true;
        $settings->scanContent = true;
        $settings->scanTemplates = true;
        $settings->dynamicReferencesUncertain = true;
        $settings->findUnindexedFiles = true;
        $settings->hashDuplicates = true;

        $this->resetServices();
    }

    protected function tearDown(): void
    {
        Event::off(Queue::class, Queue::EVENT_AFTER_PUSH, [$this, 'catchJob']);
        $this->restoreConsoleRequest();
        Craft::$app->getUser()->setIdentity(null);

        foreach (glob(self::$templates . '/*') ?: [] as $file) {
            @unlink($file);
        }

        // Files aren't rolled back with the database: empty the volumes and backups.
        foreach (['amTestA', 'amTestB', 'backups'] as $dir) {
            if (is_dir(self::$root . '/' . $dir)) {
                FileHelper::clearDirectory(self::$root . '/' . $dir);
            }
        }

        if ($this->savepoint?->getIsActive()) {
            $this->savepoint->rollBack();
        }
    }

    /** Services remember volumes, fields, rules and files: forget all of it between tests. */
    protected function resetServices(): void
    {
        $plugin = AssetMonitor::getInstance();

        foreach (array_keys(AssetMonitor::config()['components']) as $id) {
            $plugin->set($id, AssetMonitor::config()['components'][$id]);
        }
    }

    public function catchJob(PushEvent $event): void
    {
        $this->pushed[] = $event->job;
    }

    /**
     * Runs every job pushed, and every job those push, in order, as a queue worker would.
     */
    protected function runJobs(int $limit = 1000): int
    {
        $ran = 0;

        while ($this->pushed !== []) {
            Assert::assertLessThan($limit, $ran, 'The jobs never stopped queueing more.');
            $job = array_shift($this->pushed);
            $job->execute(Craft::$app->getQueue());
            $ran++;
        }

        return $ran;
    }

    /**
     * Runs a scan of a type to the end and returns it.
     *
     * @param array<string, mixed> $scope
     */
    protected function scan(\Tahadudhiya\AssetMonitor\enums\ScanType $type = \Tahadudhiya\AssetMonitor\enums\ScanType::FULL, array $scope = []): \Tahadudhiya\AssetMonitor\models\Scan
    {
        $this->resetServices();
        $scan = AssetMonitor::getInstance()->getScans()->start($type, $scope);
        $this->runJobs();

        return AssetMonitor::getInstance()->getScans()->get($scan->id) ?? Assert::fail('The scan disappeared.');
    }

    /** The stored usage status of an asset. */
    protected static function statusOf(Asset|int $asset): ?string
    {
        return (new \craft\db\Query())->select(['usageStatus'])->from(\Tahadudhiya\AssetMonitor\records\AssetRecord::TABLE)->where(['assetId' => $asset instanceof Asset ? $asset->id : $asset])->scalar() ?: null;
    }

    /**
     * Makes an asset look as old as the minimum age requires (fixture assets are created now).
     */
    protected static function ageAsset(Asset $asset, int $days = 40): void
    {
        $date = \craft\helpers\Db::prepareDateForDb((new \DateTime())->modify("-$days days"));
        \craft\helpers\Db::update(\craft\db\Table::ELEMENTS, ['dateCreated' => $date], ['id' => $asset->id], [], false);
        $asset->dateCreated = new \DateTime("-$days days");
    }

    // Content

    /**
     * @param list<\craft\base\FieldLayoutElement> $elements
     */
    private static function layout(string $type, array $elements): FieldLayout
    {
        $layout = new FieldLayout(['type' => $type]);
        $layout->setTabs([['name' => 'Content', 'elements' => $elements]]);

        return $layout;
    }

    private static function createVolume(string $handle, string $url): Volume
    {
        $path = self::$root . '/' . $handle;
        FileHelper::createDirectory($path);
        $fs = new Local(['name' => $handle, 'handle' => $handle, 'path' => $path, 'hasUrls' => true, 'url' => $url]);
        Assert::assertTrue(Craft::$app->getFs()->saveFilesystem($fs), Json::encode($fs->getErrors()));

        $volume = new Volume(['name' => $handle, 'handle' => $handle]);
        $volume->setFsHandle($handle);
        $volume->setFieldLayout(self::layout(Asset::class, []));
        Assert::assertTrue(Craft::$app->getVolumes()->saveVolume($volume), Json::encode($volume->getErrors()));

        return $volume;
    }

    /** A file saved as an asset. Contents default to something unique. */
    protected static function savedAsset(string $filename, ?string $contents = null, ?Volume $volume = null, ?string $folder = null): Asset
    {
        $volume ??= self::$volumeA;
        $temp = tempnam(sys_get_temp_dir(), 'assetmonitor');
        file_put_contents($temp, $contents ?? ('content of ' . $filename . ' ' . bin2hex(random_bytes(8))));
        $folderModel = $folder === null
            ? Craft::$app->getAssets()->getRootFolderByVolumeId((int)$volume->id)
            : Craft::$app->getAssets()->ensureFolderByFullPathAndVolume($folder, $volume, false);

        $asset = new Asset();
        $asset->tempFilePath = $temp;
        $asset->setFilename($filename);
        $asset->newFolderId = $folderModel?->id;
        $asset->volumeId = $volume->id;
        $asset->avoidFilenameConflicts = true;
        $asset->setScenario(Asset::SCENARIO_CREATE);
        Assert::assertTrue(Craft::$app->getElements()->saveElement($asset), Json::encode($asset->getErrors()));

        return $asset;
    }

    /**
     * @param array<string, mixed> $values
     */
    protected static function savedEntry(string $title, array $values = [], bool $enabled = true): Entry
    {
        $entry = new Entry(['sectionId' => self::$section->id, 'typeId' => self::$entryType->id, 'siteId' => self::$primarySiteId, 'title' => $title, 'slug' => strtolower(str_replace(' ', '-', $title)) . '-' . bin2hex(random_bytes(3)), 'enabled' => $enabled]);

        foreach ($values as $handle => $value) {
            $entry->setFieldValue($handle, $value);
        }

        Assert::assertTrue(Craft::$app->getElements()->saveElement($entry), Json::encode($entry->getErrors()));

        return $entry;
    }

    /**
     * A Matrix block in an entry, relating the given assets.
     *
     * @param list<int> $assetIds
     */
    protected static function savedBlock(Entry $owner, array $assetIds): Entry
    {
        $block = new Entry([
            'typeId' => (int)Craft::$app->getEntries()->getEntryTypeByHandle(self::BLOCK_TYPE)?->id,
            'fieldId' => Craft::$app->getFields()->getFieldByHandle(self::BLOCKS)?->id,
            'ownerId' => $owner->id,
            'siteId' => self::$primarySiteId,
        ]);
        $block->setFieldValue(self::ASSETS, $assetIds);
        Assert::assertTrue(Craft::$app->getElements()->saveElement($block), Json::encode($block->getErrors()));

        return $block;
    }

    protected static function writeTemplate(string $name, string $contents): void
    {
        file_put_contents(self::$templates . '/' . $name, $contents);
    }

    // Requests

    /**
     * @param string[] $permissions
     */
    protected function signIn(bool $admin, array $permissions = ['accessCp']): TestUser
    {
        $user = new TestUser();
        $user->id = (int)(new \craft\db\Query())->select(['id'])->from(\craft\db\Table::USERS)->orderBy(['id' => SORT_ASC])->scalar();
        $user->username = 'am-test';
        $user->admin = $admin;
        $user->grantedPermissions = $permissions;
        Craft::$app->getUser()->setIdentity($user);

        return $user;
    }

    /** Permissions to view, save and delete assets in both test volumes. */
    protected static function assetPermissions(): array
    {
        $permissions = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $permissions[] = "editSite:$site->uid";
        }

        foreach ([self::$volumeA, self::$volumeB] as $volume) {
            array_push($permissions, "viewAssets:$volume->uid", "saveAssets:$volume->uid", "deleteAssets:$volume->uid", "viewPeerAssets:$volume->uid", "savePeerAssets:$volume->uid", "deletePeerAssets:$volume->uid");
        }

        return $permissions;
    }

    /**
     * A page's block rendered with the variables its controller gave it (the control panel layout
     * needs a web session the console app can't have).
     */
    protected static function html(?Response $response, string $block = 'content'): string
    {
        Assert::assertNotNull($response);
        $behavior = $response->getBehavior(\craft\web\TemplateResponseBehavior::NAME);
        Assert::assertInstanceOf(\craft\web\TemplateResponseBehavior::class, $behavior);
        $view = Craft::$app->getView();
        $view->setTemplateMode(\craft\web\View::TEMPLATE_MODE_CP);
        $view->registerTwigExtension(new \Tahadudhiya\AssetMonitor\web\twig\Extension());

        return $view->getTwig()->load($behavior->template)->renderBlock($block, $behavior->variables + $view->getTwig()->getGlobals());
    }

    /**
     * Runs an Asset Monitor controller action as a control panel request, with a valid CSRF token
     * unless told otherwise.
     *
     * @param class-string<\craft\web\Controller> $class
     * @param array<string, mixed> $params
     */
    protected function runAction(string $class, string $id, string $action, array $params = [], ?TestUser $user = null, bool $withCsrf = true, string $method = 'POST', bool $json = true, array $routeParams = []): ?Response
    {
        $path = "/admin/actions/asset-monitor/$id/$action";
        $_COOKIE = [];
        $headers = $json ? ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'] : [];
        $this->useWebRequest($method, $path, $headers);
        $user ??= Craft::$app->getUser()->getIdentity();

        if ($withCsrf) {
            $request = Craft::$app->getRequest();
            $token = $request->getCsrfToken();
            $cookie = Craft::$app->getResponse()->getCookies()->get($request->csrfParam);
            Assert::assertNotNull($cookie);
            $_COOKIE[$request->csrfParam] = Craft::$app->getSecurity()->hashData(serialize([$request->csrfParam, $cookie->value]), $request->cookieValidationKey);
            $params[$request->csrfParam] = $token;
            $this->useWebRequest($method, $path, $headers);
        }

        if ($user !== null) {
            Craft::$app->getUser()->setIdentity($user);
        }

        $request = Craft::$app->getRequest();

        if ($method === 'GET') {
            $request->setQueryParams($params);
        } else {
            $request->setBodyParams($params);
        }

        $controller = new $class($id, AssetMonitor::getInstance());
        $response = $controller->runAction($action, $routeParams);

        return $response instanceof Response ? $response : null;
    }

    /**
     * @param array<string, string> $headers
     */
    private function useWebRequest(string $method, string $path, array $headers): void
    {
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['SCRIPT_FILENAME'] = '/var/www/html/web/index.php';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        unset($_SERVER['HTTP_ACCEPT'], $_SERVER['HTTP_X_REQUESTED_WITH']);

        foreach ($headers as $name => $value) {
            $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        foreach (['request', 'response'] as $id) {
            $this->consoleComponents[$id] ??= Craft::$app->get($id);
        }

        Craft::$app->set('request', Craft::createObject(App::webRequestConfig()));
        Craft::$app->set('response', Craft::createObject(App::webResponseConfig()));
    }

    private function restoreConsoleRequest(): void
    {
        foreach ($this->consoleComponents as $id => $component) {
            Craft::$app->set($id, $component);
        }

        $this->consoleComponents = [];
        $_COOKIE = [];
    }
}
