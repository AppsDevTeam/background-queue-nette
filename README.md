# Background Queue for Nette using RabbitMQ

## 1 Installation & Configuration

### 1.1 Installation

```
composer require adt/background-queue-nette
```

### 1.2 Configuration

```neon
parameters:
	database:
		serverVersion: '8.0'
		driver: pdo_mysql
		host: %env.DB_HOST%
		port: %env.DB_PORT%
		user: %env.DB_USER%
		password: %env.DB_PASSWORD%
		dbname: %env.DB_DBNAME%

	backgroundQueue:
		queue: %env.PROJECT_NAME%

extensions:
	backgroundQueue: ADT\BackgroundQueueNette\DI\BackgroundQueueExtension

backgroundQueue:
	callbacks:
		sendEmail: [@App\Model\Mailer, sendEmail]
		sendEmail2: # možnost specifikace jiné fronty pro tento callback
			callback: [@App\Model\Mailer, sendEmail]
			queue: some_other_queue
			clearParametersOnFinish: true # nepovinné, přebíjí globální volbu níže
	notifyOnNumberOfAttempts: 5 # počet pokusů o zpracování záznamu před zalogováním
	tempDir: %tempDir%
	locksDir: %locksDir% # cesta pro uložení zámku proti vícenásobnému spuštění commandů
	connection: %database% # parametry predavane do Doctrine\Dbal\Connection
	queue: %backgroundQueue.queue% # název fronty, do které se ukládají a ze které se vybírají záznamy
	tableName: background_job # nepovinné, název tabulky, do které se budou ukládat jednotlivé joby
	logger: Tracy\Bridges\Psr\TracyToPsrLoggerAdapter(\Tracy\Debugger::getLogger()) # nepovinné, musí implementovat psr/log LoggerInterface
	onBeforeProcess: null # nepovinné
	onError: [ADT\Utils\Guzzle, handleException]  # nepovinné
	onAfterProcess: null # nepovinné
	onProcessingGetMetadata: null # nepovinné
	finishedJobRetention: 0 # nepovinné, po kolika sekundách od vyřízení background-queue:process smaže dokončené joby (0 = nemazat)
	clearParametersOnFinish: false # nepovinné, po úspěšném dokončení vymazat parametry jobu (citlivá data), viz README adt/background-queue 2.6
```

Tabulku fronty definuje knihovna, ne projekt. S Doctrine ORM (Nettrine) extension sama zaregistruje `ADT\BackgroundQueue\Doctrine\SchemaSubscriber`: tabulky fronty jsou pak ve schématu entit a jejich vznik i změny po aktualizaci knihovny vygeneruje `migrations:diff` jako běžnou migraci (projekt tabulku z diffu nevylučuje). Entita namapovaná na tabulku fronty schéma shodí. Bez ORM nebo s frontou v jiné databázi než entity ji zakládá a mění vlastní migrace projektu nad tou databází, definici dává `BackgroundQueue::addTableToSchema()`; command `background-queue:update-schema` od verze 3.8 není. Viz README adt/background-queue 1.2.

### 1.3 Broker (optional)

To get the best possible performance and user convenience, it's recommended to use AMQP broker (eg. RabbitMQ) https://github.com/AppsDevTeam/background-queue#131-php-amqplib-installation and configure it like this:

```neon
parameters:
	backgroundQueue:
		...
		broker:
			connection:
				host: %env.BROKER_HOST%
				port: %env.BROKER_PORT%
				user: %env.BROKER_USER%
				password: %env.BROKER_PASSWORD%
			queue:
				arguments: {'x-queue-type': ['S', 'quorum']} 

services:
	backgroundQueue.broker.manager: ADT\BackgroundQueue\Broker\PhpAmqpLib\Manager(%backgroundQueue.broker.connection%, %backgroundQueue.broker.queue%)
	backgroundQueue.broker.producer: ADT\BackgroundQueue\Broker\PhpAmqpLib\Producer
	backgroundQueue.broker.consumer: ADT\BackgroundQueue\Broker\PhpAmqpLib\Consumer

backgroundQueue:
	...
	producer: @backgroundQueue.broker.producer
	waitingJobExpiration: 1000
```

### 1.4 Proxy (optional)

To avoid service circular references, it's recommended to use https://github.com/AppsDevTeam/nette-proxy and set BackgroundQueue as lazy:

```
services:
	backgroundQueue.service:
		tags: [lookyman.lazy]
```

## 2. Usage

https://github.com/AppsDevTeam/background-queue#2-pou%C5%BEit%C3%AD
