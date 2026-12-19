<?php

namespace ADT\BackgroundQueueNette\DI;

use ADT\BackgroundQueue\BackgroundQueue;
use ADT\BackgroundQueue\Broker\Dbal\Producer as DbalProducer;
use ADT\BackgroundQueue\Console\ClearFinishedCommand;
use ADT\BackgroundQueue\Console\ConsumeCommand;
use ADT\BackgroundQueue\Console\MonitorCommand;
use ADT\BackgroundQueue\Console\ProcessCommand;
use ADT\BackgroundQueue\Console\ReloadConsumersCommand;
use ADT\BackgroundQueue\Console\ShutdownConsumersCommand;
use ADT\BackgroundQueue\Console\UpdateSchemaCommand;
use ADT\BackgroundQueue\Doctrine\SchemaSubscriber;
use Doctrine\ORM\Tools\ToolEvents;
use Nette\DI\CompilerExtension;
use Nette\Schema\Expect;
use Nette\Schema\Processor;
use Nette\Schema\Schema;
use stdClass;

/** @noinspection PhpUnused */
class BackgroundQueueExtension extends CompilerExtension
{
	public function getConfigSchema(): Schema
	{
		return Expect::structure([
			'callbacks' => Expect::arrayOf(
				Expect::anyOf(
					Expect::type('callable'),  // callbackName => callback
					Expect::structure([              // callbackName => callback + queue
						'callback' => Expect::type('callable')->required(),
						'queue' => Expect::string()->nullable(),
						'priority' => Expect::int()->min(1)->nullable(),
						// null = řídí se globální volbou clearParametersOnFinish
						'clearParametersOnFinish' => Expect::bool()->nullable(),
					])
				),
				'string'
			)->required(),
			'notifyOnNumberOfAttempts' => Expect::int()->min(1)->required(),
			'tempDir' => Expect::string()->required(),
			'locksDir' => Expect::string()->required(),
			'queue' => Expect::string()->required(),
			'bulkSize' => Expect::int(1)->min(1),
			'priorities' => Expect::arrayOf(Expect::int()->min(1)->max(999))->default([1])->mergeDefaults(false),
			'connection' => Expect::string(),
			'tableName' => Expect::string('background_job'),
			'producer' => Expect::string()->nullable(),
			'waitingJobExpiration' => Expect::int(1000),
			// Jak dlouho (v sekundách) smí job zůstat ve stavu PROCESSING bez jediného zápisu, než ho
			// reaper prohlásí za osiřelého po zabitém konzumerovi. 0 reaper vypne. Musí být s rezervou
			// delší než nejdelší běh callbacku, který se nehlásí přes BackgroundQueue::heartbeat().
			'stalledJobTimeout' => Expect::int(3600)->min(0),
			// Minimální prodleva (v sekundách) mezi dvěma zápisy heartbeat(). Tep chodí z každého dotazu
			// callbacku, takže throttling drží zátěž na jednom UPDATE za minutu na běžící job.
			'heartbeatInterval' => Expect::int(60)->min(0),
			// Soubor, podle kterého konzumer pozná, zda je tento uzel leader clusteru (obsah `1`) a smí
			// brát joby. Režim zapíná existence adresáře souboru (mountuje infrastruktura), null = vypnuto
			// natvrdo. Viz README knihovny 6.3.
			'leaderFile' => Expect::string('/run/cluster-leader/is-leader')->nullable(),
			// Kolik sekund musí být uzel leaderem (mtime leaderFile), než na něm konzumeři začnou - rezerva
			// na zastavení konzumerů předchozího leadera.
			'leaderStartDelay' => Expect::int(30)->min(0),
			// Po kolika sekundách od vyřízení smaže background-queue:process dokončené (FINISHED, REDUNDANT)
			// joby. 0 = nemazat. Viz README knihovny 2.6.
			'finishedJobRetention' => Expect::int(0)->min(0),
			// Po úspěšném dokončení vymazat parametry jobu (lze přebít u callbacku). Viz README knihovny 2.6.
			'clearParametersOnFinish' => Expect::bool(false),
			'logger'=> Expect::anyOf(Expect::type(\Nette\DI\Definitions\Statement::class),  Expect::type(\Nette\DI\Statement::class))->nullable(),
			'onBeforeProcess' => Expect::type('callable')->nullable(),
			'onError' => Expect::type('callable')->nullable(),
			'onAfterProcess' => Expect::type('callable')->nullable(),
			'onProcessingGetMetadata' => Expect::type('callable')->nullable(),
			'parametersFormat' => Expect::string()->nullable(),
			'allowedParameterClasses' => Expect::listOf('string')->default([]),
		]);
	}

	public function loadConfiguration(): void
	{
		// nette/di 2.4
		$this->config = $config = $this->objectToArray((new Processor)->process($this->getConfigSchema(), $this->config));
		$builder = $this->getContainerBuilder();

		foreach ($config['callbacks'] as $callbackName => $callbackData) {
			if (!isset($callbackData['callback'])) {
				// structure unification:
				// from: callbackName => callback
				// to: callbackName => callback + queue

				$config['callbacks'][$callbackName] = [
					'callback' => $callbackData,
					'queue' => null,
					'priority' => null,
					'clearParametersOnFinish' => null,
				];
			}
		}

		// service registration

		$builder->addDefinition($this->prefix('service'))
			->setFactory(BackgroundQueue::class)
			->setArguments(['config' => $config]);

		// command registration

		$defs[] = $builder->addDefinition($this->prefix('clearFinishedCommand'))
			->setFactory(ClearFinishedCommand::class)
			->setAutowired(false);

		$defs[] = $builder->addDefinition($this->prefix('processCommand'))
			->setFactory(ProcessCommand::class)
			->setAutowired(false);

		if ($config['producer']) {
			$builder->addDefinition($this->prefix('consumeCommand'))
				->setFactory(ConsumeCommand::class)
				->setAutowired(false);

			$defs[] = $builder->addDefinition($this->prefix('reloadConsumerCommand'))
				->setFactory(ReloadConsumersCommand::class)
				->setAutowired(false);

			$defs[] = $builder->addDefinition($this->prefix('shutdownConsumerCommand'))
				->setFactory(ShutdownConsumersCommand::class)
				->setAutowired(false);
		}

		$defs[] = $builder->addDefinition($this->prefix('updateSchemaCommand'))
			->setFactory(UpdateSchemaCommand::class)
			->setAutowired(false);

		$defs[] = $builder->addDefinition($this->prefix('monitorCommand'))
			->setFactory(MonitorCommand::class)
			->setAutowired(false);

		foreach ($defs as $_def) {
			$_def->addSetup('setLocksDir', [$config['locksDir']]);
		}

		// Tabulky fronty ve schématu entit - jejich změny chodí migracemi projektu. Nettrine přidá službu typu
		// EventSubscriber do event manageru ORM sám.
		if (class_exists(ToolEvents::class)) {
			$builder->addDefinition($this->prefix('schemaSubscriber'))
				->setFactory(SchemaSubscriber::class, ['@' . $this->prefix('service')])
				->setAutowired(false);
		}
	}

	public function beforeCompile(): void
	{
		$builder = $this->getContainerBuilder();
		$producer = $this->config['producer'] ?? null;
		if (!$builder->hasDefinition($this->prefix('schemaSubscriber')) || !is_string($producer) || !str_starts_with($producer, '@')) {
			return;
		}

		$name = substr($producer, 1);
		$name = $builder->hasDefinition($name) ? $name : $builder->getByType($name);
		$type = $name !== null ? $builder->getDefinition($name)->getType() : null;
		if ($type !== null && is_a($type, DbalProducer::class, true)) {
			$builder->getDefinition($this->prefix('schemaSubscriber'))->setArgument('withControlTable', true);
		}
	}

	private function objectToArray($array)
	{
		if (is_array($array)) {
			foreach ($array as $key => $value) {
				if (is_array($value)) {
					$array[$key] = $this->objectToArray($value);
				}
				if ($value instanceof stdClass) {
					$array[$key] = $this->objectToArray((array)$value);
				}
			}
		}
		if ($array instanceof stdClass) {
			return $this->objectToArray((array)$array);
		}
		return $array;
	}
}
