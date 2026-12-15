<?php

declare(strict_types=1);

namespace Drupal\lws_authz\Policy;

/**
 * A constraint or a refinement (lws10-odrl-profile §9, §10, ODRL).
 *
 * A constraint of a permission limits when it applies: by the client, the
 * purpose or the time (§9). A refinement of an asset collection limits which
 * of its members it applies to: by format or type (§10). Both have the same
 * shape; the right operand is kept as plain strings, a URI, media type or
 * xsd:dateTime, and written in its JSON-LD form: a string for a client or a
 * media type, a node object for a purpose or type URI, a value object for a
 * dateTime.
 */
final class Constraint {

  /**
   * The operators each left operand supports (DESIGN.md §6.5).
   *
   * A constraint with any other operand or operator is not valid. "type"
   * compares a set, the resource's types, so its "eq" means "includes".
   */
  public const OPERATORS = [
    'client' => ['eq', 'neq', 'isAnyOf', 'isNoneOf'],
    'purpose' => ['eq', 'isAnyOf'],
    'dateTime' => ['eq', 'lt', 'lteq', 'gt', 'gteq'],
    'format' => ['eq', 'neq', 'isAnyOf', 'isNoneOf'],
    'type' => ['eq', 'isAnyOf', 'isAllOf', 'isNoneOf'],
  ];

  /**
   * The left operands of the constraints of a permission (§9).
   */
  public const CONSTRAINTS = ['client', 'purpose', 'dateTime'];

  /**
   * The left operands of the refinements of an asset collection (§10).
   */
  public const REFINEMENTS = ['format', 'type'];

  /**
   * The operators whose right operand is a list.
   */
  public const LIST_OPERATORS = ['isAnyOf', 'isAllOf', 'isNoneOf'];

  /**
   * The left operands whose right operand is a URI, as a node object.
   */
  private const NODES = ['purpose', 'type'];

  /**
   * Constructs a constraint.
   *
   * @param string $leftOperand
   *   What is constrained.
   * @param string $operator
   *   How it is compared.
   * @param string|list<string> $rightOperand
   *   What it is compared with, as plain strings: a list for the list
   *   operators.
   */
  public function __construct(
    public readonly string $leftOperand,
    public readonly string $operator,
    public readonly string|array $rightOperand,
  ) {}

  /**
   * The constraint as JSON-LD (lws10-odrl-profile §9).
   *
   * @return array{leftOperand: string, operator: string, rightOperand: mixed}
   *   The constraint object.
   */
  public function toJson(): array {
    $value = fn (string $value): string|array => match (TRUE) {
      in_array($this->leftOperand, self::NODES, TRUE) => ['id' => $value],
      $this->leftOperand === 'dateTime' => ['@value' => $value, 'type' => OdrlProfile::XSD_DATE_TIME],
      default => $value,
    };
    return [
      'leftOperand' => $this->leftOperand,
      'operator' => $this->operator,
      'rightOperand' => is_array($this->rightOperand) ? array_map($value, $this->rightOperand) : $value($this->rightOperand),
    ];
  }

  /**
   * A constraint as it was stored, from toJson() or before 15 December 2026.
   *
   * Stored constraints were validated, but evaluation trusts nothing: one
   * that cannot be read never holds.
   */
  public static function fromJson(mixed $json): self {
    if (!is_array($json) || !is_string($json['leftOperand'] ?? NULL) || !is_string($json['operator'] ?? NULL)) {
      return new self('', '', '');
    }
    $right = $json['rightOperand'] ?? NULL;
    $values = is_array($right) && array_is_list($right) ? array_map(self::plain(...), $right) : self::plain($right);
    return match (TRUE) {
      is_string($values) => new self($json['leftOperand'], $json['operator'], $values),
      is_array($values) && !in_array(NULL, $values, TRUE) => new self($json['leftOperand'], $json['operator'], $values),
      default => new self($json['leftOperand'], $json['operator'], ''),
    };
  }

  /**
   * The plain string of a right operand value.
   *
   * A string, the "id" of a node object, or the "@value" of a value object;
   * NULL for anything else.
   */
  public static function plain(mixed $value): ?string {
    if (is_string($value)) {
      return $value;
    }
    if (!is_array($value)) {
      return NULL;
    }
    foreach (['id', '@id', '@value'] as $key) {
      if (is_string($value[$key] ?? NULL)) {
        return $value[$key];
      }
    }
    return NULL;
  }

}
