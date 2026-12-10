<?php

namespace SpecShaper\EncryptBundle\Tests\Integration;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use SpecShaper\EncryptBundle\Annotations\Encrypted;
use SpecShaper\EncryptBundle\Encryptors\AesCbcEncryptor;
use SpecShaper\EncryptBundle\Encryptors\AesGcmEncryptor;
use SpecShaper\EncryptBundle\Encryptors\EncryptorInterface;
use SpecShaper\EncryptBundle\EventListener\DoctrineEncryptListener;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class DoctrineEncryptListenerTest extends TestCase
{
    private const TEST_KEY = 'YBmNcBGfrZoayB+V254wdYa/abvxSUWJsjCtlMc1tRI=';

    public function testEncryptsEmbeddedFieldsOnInsertAndUpdate(): void
    {
        $encryptor = new AesGcmEncryptor(new EventDispatcher());
        $encryptor->setSecretKey(self::TEST_KEY);
        $em = $this->createEntityManager($encryptor);
        $connection = $em->getConnection();

        $order = new EncryptedOrder();
        $order->billing = new EncryptedAddress('Doe');
        $order->shipping = new EncryptedShipping(new EncryptedAddress('Smith'));
        $order->reference = 'order-1';
        $em->persist($order);
        $em->flush();

        $inserted = $connection->fetchAssociative('SELECT * FROM encrypted_orders');
        self::assertStringEndsWith('<ENC>', $inserted['billing_lastName']);
        self::assertSame('Doe', $encryptor->decrypt($inserted['billing_lastName'], 'billing.lastName'));
        self::assertSame('Smith', $encryptor->decrypt($inserted['shipping_address_lastName'], 'shipping.address.lastName'));
        self::assertSame('order-1', $encryptor->decrypt($inserted['reference'], 'reference'));
        self::assertSame('Doe', $order->billing->getLastName());
        self::assertSame('Smith', $order->shipping->address->getLastName());
        self::assertSame('order-1', $order->reference);

        $order->billing->setLastName('Lee');
        $em->flush();

        $updated = $connection->fetchAssociative('SELECT * FROM encrypted_orders');
        self::assertSame('Lee', $encryptor->decrypt($updated['billing_lastName'], 'billing.lastName'));
        self::assertSame($inserted['shipping_address_lastName'], $updated['shipping_address_lastName']);
        self::assertSame($inserted['reference'], $updated['reference']);
        self::assertSame('Lee', $order->billing->getLastName());

        $em->flush();
        self::assertSame($updated, $connection->fetchAssociative('SELECT * FROM encrypted_orders'));

        $em->clear();
        $reloaded = $em->find(EncryptedOrder::class, $order->id);
        self::assertSame('Lee', $reloaded->billing->getLastName());
        self::assertSame('Smith', $reloaded->shipping->address->getLastName());
        self::assertSame('order-1', $reloaded->reference);
    }

    public function testLoadsExistingEmbeddedCiphertext(): void
    {
        $encryptor = new AesCbcEncryptor(new EventDispatcher());
        $encryptor->setSecretKey(self::TEST_KEY);
        $em = $this->createEntityManager($encryptor);
        $connection = $em->getConnection();

        $ciphertext = '5hhCphjZSgXvZgAu9t3O99fnFsdDgHr67QR7lf8NVZdgHTH8Dj/gsfQ+AI2agJOc<ENC>';
        $connection->insert('encrypted_orders', ['id' => 1, 'billing_lastName' => $ciphertext]);

        $order = $em->find(EncryptedOrder::class, 1);
        self::assertSame('Honey, where are my pants?', $order->billing->getLastName());
        self::assertNull($order->shipping->address->getLastName());

        $order->reference = 'order-2';
        $em->flush();
        self::assertSame($ciphertext, $connection->fetchOne('SELECT billing_lastName FROM encrypted_orders'));
    }

    private function createEntityManager(EncryptorInterface $encryptor): EntityManager
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('The pdo_sqlite extension is required.');
        }

        if (PHP_VERSION_ID >= 80400 && method_exists(ORMSetup::class, 'createAttributeMetadataConfig')) {
            $config = ORMSetup::createAttributeMetadataConfig([__DIR__], true);
            if (method_exists($config, 'enableNativeLazyObjects')) {
                $config->enableNativeLazyObjects(true);
            }
        } else {
            $config = ORMSetup::createAttributeMetadataConfiguration([__DIR__], true);
        }

        $params = ['driver' => 'pdo_sqlite', 'memory' => true];
        $events = new EventManager();
        $em = method_exists(EntityManager::class, 'create')
            ? EntityManager::create($params, $config, $events)
            : new EntityManager(DriverManager::getConnection($params), $config, $events);

        $events->addEventListener(
            [Events::onFlush, Events::postLoad, Events::postUpdate],
            new DoctrineEncryptListener($encryptor, $em, [Encrypted::class], false)
        );

        (new SchemaTool($em))->createSchema([$em->getClassMetadata(EncryptedOrder::class)]);

        return $em;
    }
}

#[ORM\Entity]
#[ORM\Table(name: 'encrypted_orders')]
class EncryptedOrder
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Embedded]
    public EncryptedAddress $billing;

    #[ORM\Embedded]
    public EncryptedShipping $shipping;

    #[ORM\Column(nullable: true)]
    #[Encrypted]
    public ?string $reference = null;
}

#[ORM\Embeddable]
class EncryptedShipping
{
    public function __construct(
        #[ORM\Embedded]
        public EncryptedAddress $address
    ) {
    }
}

#[ORM\Embeddable]
class EncryptedAddress
{
    public function __construct(
        #[ORM\Column(nullable: true)]
        #[Encrypted]
        private ?string $lastName = null
    ) {
    }

    public function getLastName(): ?string
    {
        return $this->lastName;
    }

    public function setLastName(string $lastName): void
    {
        $this->lastName = $lastName;
    }
}
