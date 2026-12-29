<?php

namespace Cheft\Appraisal\Tests\Support;

use Cheft\Appraisal\Persistence\Schema\FoundationSchema;
use Cheft\Appraisal\Persistence\Schema\VersionedSchema;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\DatabasePresenceVerifier;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\TestCase;

abstract class IsolatedDatabaseTestCase extends TestCase
{
    protected const TIME = '2026-12-27 12:00:00';

    private static Manager $database;

    private static mixed $previousContainer;

    private static mixed $previousFacade;

    private static mixed $previousResolver;

    private static mixed $previousDispatcher;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$previousContainer = Container::getInstance();
        self::$previousFacade = Facade::getFacadeApplication();
        self::$previousResolver = Model::getConnectionResolver();
        self::$previousDispatcher = Model::getEventDispatcher();
        $container = new Container;
        Container::setInstance($container);
        $container->instance('config', new Repository);
        self::$database = new Manager($container);
        self::$database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
        self::$database->setEventDispatcher(new Dispatcher($container));
        self::$database->setAsGlobal();
        Model::clearBootedModels();
        self::$database->bootEloquent();
        $container->instance('db', self::$database->getDatabaseManager());
        $container->bind('db.schema', fn () => self::$database->schema());
        $container->instance('validator', new Factory(new Translator(new ArrayLoader, 'en'), $container));
        $container->make('validator')->setPresenceVerifier(new DatabasePresenceVerifier(self::$database->getDatabaseManager()));
        $container->instance('translator', new Translator(new ArrayLoader, 'en'));
        $container->instance('encrypter', new Encrypter(str_repeat('x', 32), 'AES-256-CBC'));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        foreach (['tickets', 'ticket_messages', 'payment_orders', 'sms_logs'] as $name) {
            Schema::create($name, fn (Blueprint $table) => $table->id());
        }
        FoundationSchema::install();
        VersionedSchema::install();
        DB::table('users')->insert(['id' => 1, 'name' => 'Test staff']);
        DB::table('users')->insert(['id' => 2, 'name' => 'Test applicant']);
        DB::table('appraisal_categories')->insert(['id' => 1, 'name' => 'Painting', 'slug' => 'painting']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        self::$database->getDatabaseManager()->disconnect();
        Model::clearBootedModels();
        if (self::$previousResolver) {
            Model::setConnectionResolver(self::$previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }
        if (self::$previousDispatcher) {
            Model::setEventDispatcher(self::$previousDispatcher);
        } else {
            Model::unsetEventDispatcher();
        }
        Container::setInstance(self::$previousContainer);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(self::$previousFacade);
        parent::tearDownAfterClass();
    }

    protected function insert(string $table, array $attributes): int
    {
        if ($table === 'appraisal_cases') {
            $attributes['category_id'] ??= 1;
        }

        if ($table === 'appraisal_forms') {
            $attributes['title'] ??= $attributes['code'];
        }

        return DB::table($table)->insertGetId($attributes + ['created_at' => self::TIME, 'updated_at' => self::TIME]);
    }
}
