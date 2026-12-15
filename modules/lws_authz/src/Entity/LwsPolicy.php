<?php

declare(strict_types=1);

namespace Drupal\lws_authz\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lws_authz\Policy\Constraint;
use Drupal\lws_authz\Policy\LwsPolicyStorageSchema;
use Drupal\lws_authz\Policy\Permission;
use Drupal\lws_authz\Policy\Target;
use Drupal\user\EntityOwnerTrait;
use Drupal\views\EntityViewsData;

/**
 * A stored access policy: one permission of an ODRL policy (DESIGN.md D5).
 *
 * A permission an administrator gives, or one of the permissions of the
 * Agreements of an access grant (lws10-odrl-profile §4.4). Storage
 * controllers need none: they may do anything in their storage.
 */
#[ContentEntityType(
  id: 'lws_policy',
  label: new TranslatableMarkup('LWS access policy'),
  label_collection: new TranslatableMarkup('LWS access policies'),
  label_singular: new TranslatableMarkup('LWS access policy'),
  label_plural: new TranslatableMarkup('LWS access policies'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'uid',
  ],
  handlers: [
    'storage_schema' => LwsPolicyStorageSchema::class,
    'views_data' => EntityViewsData::class,
  ],
  admin_permission: 'administer lws',
  base_table: 'lws_policy',
  label_count: [
    'singular' => '@count LWS access policy',
    'plural' => '@count LWS access policies',
  ],
)]
class LwsPolicy extends ContentEntityBase implements LwsPolicyInterface {

  use EntityOwnerTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields += static::ownerBaseFieldDefinitions($entity_type);

    // The ID of an lws_storage entity, not a reference: this module does not
    // depend on lws_storage.
    $fields['storage'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Storage'))
      ->setRequired(TRUE)
      ->setSetting('unsigned', TRUE);

    $fields['source'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Source'))
      ->setDescription(new TranslatableMarkup('"admin", or "grant:{id}" for a policy an access grant made.'))
      ->setRequired(TRUE)
      ->setDefaultValue('admin')
      ->setSetting('max_length', 255)
      ->setSetting('is_ascii', TRUE);

    $fields['actions'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Actions'))
      ->setRequired(TRUE)
      ->setCardinality(BaseFieldDefinition::CARDINALITY_UNLIMITED)
      ->setSetting('max_length', 16)
      ->setSetting('is_ascii', TRUE)
      ->addPropertyConstraints('value', ['AllowedValues' => ['choices' => Permission::ACTIONS]]);

    $fields['assignee'] = BaseFieldDefinition::create('uri')
      ->setLabel(new TranslatableMarkup('Assignee'))
      ->setDescription(new TranslatableMarkup('The agent it is for; foaf:Agent for everyone, acl:AuthenticatedAgent for every authenticated agent.'))
      ->setRequired(TRUE);

    $fields['targets'] = static::targetsField();

    $fields['constraints'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Constraints'))
      ->setDescription(new TranslatableMarkup('A JSON list of constraint objects.'))
      ->setDefaultValue('[]');

    $fields['not_after'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Not after'))
      ->setDescription(new TranslatableMarkup('When its dateTime constraints end it, for purging; evaluation does not rely on it.'));

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function getStorageId(): int {
    return (int) $this->get('storage')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getSource(): string {
    return (string) $this->get('source')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function toPermission(): Permission {
    // What cannot be read permits nothing: a constraint that never holds, or
    // a target that covers nothing.
    $constraints = json_decode((string) $this->get('constraints')->value, TRUE);
    $targets = json_decode((string) $this->get('targets')->value, TRUE);
    return new Permission(
      self::values($this, 'actions'),
      (string) $this->get('assignee')->value,
      array_map(Target::fromJson(...), is_array($targets) && array_is_list($targets) ? $targets : []),
      array_map(Constraint::fromJson(...), is_array($constraints) && array_is_list($constraints) ? $constraints : [NULL]),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function setPermission(Permission $permission): static {
    $this->set('actions', $permission->actions);
    $this->set('assignee', $permission->assignee);
    $targets = array_map(static fn (Target $target): string|array => $target->toJson(), $permission->targets);
    $this->set('targets', json_encode($targets, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $constraints = array_map(static fn (Constraint $constraint): array => $constraint->toJson(), $permission->constraints);
    $this->set('constraints', json_encode($constraints, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $this->set('not_after', $permission->notAfter());
    return $this;
  }

  /**
   * The definition of the targets field, which update 11006 installs.
   */
  public static function targetsField(): BaseFieldDefinition {
    return BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Targets'))
      ->setDescription(new TranslatableMarkup('A JSON list of targets: the URIs of single resources, and AssetCollection objects of containers with everything in them.'))
      ->setRequired(TRUE)
      ->setDefaultValue('[]');
  }

  /**
   * {@inheritdoc}
   */
  public function getNotAfter(): ?int {
    $value = $this->get('not_after')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * {@inheritdoc}
   *
   * The policy is derived again, so that not_after cannot disagree with it.
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    $this->set('not_after', $this->toPermission()->notAfter());
  }

  /**
   * The values of a multi-value string field.
   *
   * @return list<string>
   *   The values.
   */
  private static function values(LwsPolicy $policy, string $field): array {
    return array_map('strval', array_column($policy->get($field)->getValue(), 'value'));
  }

}
