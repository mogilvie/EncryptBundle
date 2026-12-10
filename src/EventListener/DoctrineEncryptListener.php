<?php

namespace SpecShaper\EncryptBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Doctrine\Persistence\ObjectManager;
use ReflectionProperty;
use SpecShaper\EncryptBundle\Encryptors\EncryptorInterface;
use SpecShaper\EncryptBundle\Exception\EncryptException;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use WeakMap;

/**
 * Doctrine event listener which encrypts/decrypts entities.
 */
#[AsDoctrineListener(event: Events::postLoad, priority: 500)]
#[AsDoctrineListener(event: Events::postUpdate, priority: 500)]
#[AsDoctrineListener(event: Events::onFlush, priority: 500)]
class DoctrineEncryptListener implements DoctrineEncryptListenerInterface
{
    /**
     * Encryptor interface namespace.
     */
    public const ENCRYPTOR_INTERFACE_NS = EncryptorInterface::class;

    /**
     * An array of annotations which are to be encrypted.
     * The default and initial is the bundle Encrypted Class.
     */
    protected array $annotationArray;

    /**
     * Caches information on an entity's encrypted fields in an array keyed on
     * the entity's class name. The value will be a list of Reflected fields that are encrypted.
     */
    protected array $encryptedFieldCache = [];

    /** @var WeakMap<ClassMetadata, array<string, ReflectionProperty>> */
    private WeakMap $encryptedEmbeddedFieldCache;

    private array $rawValues = [];

    private bool $isDisabled;

    /**
     * @param EntityManagerInterface $em Deprecated in favour of fetching object manager from event args.
     */
    public function __construct(
        private readonly EncryptorInterface $encryptor,
        private readonly EntityManagerInterface $em,
        array $annotationArray,
        bool $isDisabled
    ) {
        $this->annotationArray = $annotationArray;
        $this->isDisabled = $isDisabled;
        $this->encryptedEmbeddedFieldCache = new WeakMap();
    }

    public function getEncryptor(): EncryptorInterface
    {
        return $this->encryptor;
    }

    /**
     * Set Is Disabled.
     *
     * Used to programmatically disable encryption on flush operations.
     * Decryption still occurs if values have the <ENC> suffix.
     */
    public function setIsDisabled(?bool $isDisabled = true): DoctrineEncryptListenerInterface
    {
        $this->isDisabled = $isDisabled;

        return $this;
    }

    /**
     * @throws EncryptException
     */
    public function onFlush(OnFlushEventArgs $args): void
    {
        if ($this->isDisabled) {
            return;
        }

        $objectManager = $args->getObjectManager();
        $unitOfWork = $objectManager->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            $this->processFields($objectManager, $entity, true, true);
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $this->processFields($objectManager, $entity, true, false);
        }
    }

    /**
     * Listen a postLoad lifecycle event. Checking and decrypt entities
     * which have @Encrypted annotations.
     *
     * @throws EncryptException
     */
    public function postLoad(LifecycleEventArgs $args): void
    {
        $entity = $args->getObject();

        // Decrypt the entity fields.
        $this->processFields($args->getObjectManager(), $entity, false, false);
    }

    /**
     * Decrypt a value.
     *
     * If the value is an object, or if it does not contain the suffic <ENC> then return the value iteslf back.
     * Otherwise, decrypt the value and return.
     */
    public function decryptValue(?string $value, ?string $columnName): ?string
    {
        // Else decrypt value and return.
        return $this->encryptor->decrypt($value, $columnName);
    }

    public function getEncryptionableProperties(array $allProperties): array
    {
        $encryptedFields = [];

        foreach ($allProperties as $refProperty) {
            if ($this->isEncryptedProperty($refProperty)) {
                $encryptedFields[] = $refProperty;
            }
        }

        return $encryptedFields;
    }

    /**
     * Process (encrypt/decrypt) entities fields.
     */
    protected function processFields(ObjectManager $objectManager, object $entity, bool $isEncryptOperation, bool $isInsert): bool
    {
        $meta = $objectManager->getClassMetadata(get_class($entity));
        $properties = [];
        foreach ($this->getEncryptedFields($objectManager, $entity) as $refProperty) {
            $field = $refProperty->getName();
            if (!isset($meta->embeddedClasses[$field])) {
                $properties[$field] = $refProperty;
            }
        }

        if ($meta->embeddedClasses) {
            $properties += $this->getEncryptedEmbeddedFields($meta);
        }

        // If no encrypted properties, return false.
        if (empty($properties)) {
            return false;
        }

        $unitOfWork = $objectManager->getUnitOfWork();
        $oid = spl_object_id($entity);

        foreach ($properties as $field => $refProperty) {
            $isEmbedded = str_contains($field, '.');
            $value = $isEmbedded ? $meta->getFieldValue($entity, $field) : $refProperty->getValue($entity);

            // Skip any null values.
            if (null === $value) {
                continue;
            }

            if (is_object($value)) {
                throw new EncryptException('Cannot encrypt an object at '.$refProperty->class.':'.$refProperty->getName(), $value);
            }

            if ($isEncryptOperation && !isset($unitOfWork->getEntityChangeSet($entity)[$field])) {
                continue;
            }

            $newValue = $isEncryptOperation
                ? $this->encryptor->encrypt($value, $field)
                : $this->decryptValue($value, $field);
            if ($isEmbedded) {
                $meta->setFieldValue($entity, $field, $newValue);
            } else {
                $refProperty->setValue($entity, $newValue);
            }

            if ($isEncryptOperation) {
                $unitOfWork->recomputeSingleEntityChangeSet($meta, $entity);
                $this->rawValues[$oid][$field] = $value;
            } else {
                // Tell Doctrine the original value was the decrypted one.
                $unitOfWork->setOriginalEntityProperty($oid, $field, $newValue);
            }
        }

        if ($isInsert) {
            $this->restoreRawValues($objectManager, $entity);
        }

        return true;
    }

    public function postUpdate(LifecycleEventArgs $args): void
    {
        $this->restoreRawValues($args->getObjectManager(), $args->getObject());
    }

    private function restoreRawValues(ObjectManager $objectManager, object $entity): void
    {
        $oid = spl_object_id($entity);
        if (!isset($this->rawValues[$oid])) {
            return;
        }

        $meta = $objectManager->getClassMetadata(get_class($entity));
        $unitOfWork = $objectManager->getUnitOfWork();
        foreach ($this->rawValues[$oid] as $field => $rawValue) {
            $meta->setFieldValue($entity, $field, $rawValue);
            $unitOfWork->setOriginalEntityProperty($oid, $field, $rawValue);
        }

        unset($this->rawValues[$oid]);
    }

    /**
     * @return array<string, ReflectionProperty>
     */
    protected function getEncryptedFields(ObjectManager $objectManager, object $entity): array
    {
        $reflectionClass = $this->getOriginalEntityReflection($objectManager, $entity);

        $className = $reflectionClass->getName();

        if (isset($this->encryptedFieldCache[$className])) {
            return $this->encryptedFieldCache[$className];
        }

        $properties = $reflectionClass->getProperties();

        $encryptedFields = [];

        foreach ($properties as $key => $refProperty) {

            if ($this->isEncryptedProperty($refProperty)) {
                $encryptedFields[$key] = $refProperty;
            }
        }

        $this->encryptedFieldCache[$className] = $encryptedFields;

        return $encryptedFields;
    }

    /** @return array<string, ReflectionProperty> */
    private function getEncryptedEmbeddedFields(ClassMetadata $meta): array
    {
        if (isset($this->encryptedEmbeddedFieldCache[$meta])) {
            return $this->encryptedEmbeddedFieldCache[$meta];
        }

        $encryptedFields = [];
        foreach ($meta->getFieldNames() as $field) {
            // ORM 2 returns arrays, while ORM 3 returns mapping objects with public properties.
            $mapping = (array) $meta->getFieldMapping($field);
            if (!isset($mapping['originalClass'], $mapping['originalField'])) {
                continue;
            }

            $refProperty = new ReflectionProperty($mapping['originalClass'], $mapping['originalField']);
            if ($this->isEncryptedProperty($refProperty)) {
                $encryptedFields[$field] = $refProperty;
            }
        }

        return $this->encryptedEmbeddedFieldCache[$meta] = $encryptedFields;
    }

    private function isEncryptedProperty(ReflectionProperty $refProperty)
    {

        // If PHP8, and has attributes.
        if(method_exists($refProperty, 'getAttributes')) {
            foreach ($refProperty->getAttributes() as $refAttribute) {
                if (in_array($refAttribute->getName(), $this->annotationArray)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function getOriginalEntityReflection(ObjectManager $objectManager, $entity): \ReflectionClass
    {
        $realClassName = $objectManager->getClassMetadata(get_class($entity))->getName();
        return new \ReflectionClass($realClassName);
    }
}
