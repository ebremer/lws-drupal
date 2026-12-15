<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_authz\Unit\Policy;

use Drupal\lws\Access\Action;
use Drupal\lws\Access\ResourceChange;
use Drupal\lws\Access\ResourceContext;
use Drupal\lws\Agent\RequestingAgent;
use Drupal\lws\Storage\StorageRef;
use Drupal\lws_authz\Policy\Constraint;
use Drupal\lws_authz\Policy\Permission;
use Drupal\lws_authz\Policy\PolicyEvaluator;
use Drupal\lws_authz\Policy\Target;
use Drupal\Tests\UnitTestCase;
use Ebremer\Lws\ResourceType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests permission evaluation: targets, assignees, constraints, refinements.
 *
 * Everything that cannot be evaluated must deny.
 */
#[CoversClass(PolicyEvaluator::class)]
#[Group('lws')]
final class PolicyEvaluatorTest extends UnitTestCase {

  private const STORAGE = 'https://storage.example/lws/alice/';

  private const ROOT = self::STORAGE . 'root/';

  private const BOB = 'https://id.example/bob';

  private const APP = 'https://app.example/id';

  private const NOW = 1790000000;

  /**
   * A resource context in the storage.
   *
   * @param string $path
   *   The path below the root container; a container's ends in a slash.
   * @param string|null $mediaType
   *   For an existing data resource, its media type.
   * @param list<string>|null $types
   *   For an existing resource, its user types; NULL when it does not exist.
   */
  private static function resource(string $path, ?string $mediaType = NULL, ?array $types = []): ResourceContext {
    $container = $path === '' || str_ends_with($path, '/');
    $segments = array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));
    $ancestors = [self::ROOT];
    for ($i = 1; $i < count($segments); $i++) {
      $ancestors[] = self::ROOT . implode('/', array_slice($segments, 0, $i)) . '/';
    }
    if ($path === '') {
      $ancestors = [];
    }
    $class = $container ? ResourceType::CONTAINER : ResourceType::DATA_RESOURCE;
    return new ResourceContext(
      new StorageRef(1, 'alice', self::STORAGE, ['https://id.example/alice']),
      self::ROOT . $path,
      $ancestors,
      $container,
      $mediaType,
      $types === NULL ? [] : [$class, ...$types],
    );
  }

  /**
   * A permission for bob.
   *
   * @param list<string> $actions
   *   The actions.
   * @param list<\Drupal\lws_authz\Policy\Target>|null $targets
   *   The targets; the asset collection of shared/ by default.
   * @param list<\Drupal\lws_authz\Policy\Constraint> $constraints
   *   The constraints.
   * @param string $assignee
   *   The assignee.
   */
  private static function policy(array $actions = ['read'], ?array $targets = NULL, array $constraints = [], string $assignee = self::BOB): Permission {
    return new Permission($actions, $assignee, $targets ?? [Target::collection(self::ROOT . 'shared/')], $constraints);
  }

  /**
   * Bob, using the app.
   */
  private static function bob(): RequestingAgent {
    return new RequestingAgent(self::BOB, self::APP, 'https://as.example', 'jti');
  }

  /**
   * Tests targets: single resources and asset collections, and places.
   *
   * @param list<\Drupal\lws_authz\Policy\Target> $targets
   *   The permission's targets.
   * @param string $path
   *   The resource's path below the root container.
   * @param bool $permits
   *   Whether it permits reading the resource.
   */
  #[DataProvider('targetProvider')]
  public function testTargets(array $targets, string $path, bool $permits): void {
    $policy = self::policy(['read'], $targets);
    $this->assertSame($permits, PolicyEvaluator::permits($policy, Action::Read, self::bob(), self::resource($path, 'text/plain'), self::NOW));
  }

  /**
   * Data provider for testTargets().
   *
   * @return array<string, array{list<\Drupal\lws_authz\Policy\Target>, string, bool}>
   *   The targets, the resource's path, whether it permits.
   */
  public static function targetProvider(): array {
    $asset = static fn (string $path): array => [Target::asset(self::ROOT . $path)];
    $collection = static fn (string $path, array $refinements = []): array => [Target::collection(self::ROOT . $path, array_values($refinements))];
    $container = [new Constraint('type', 'eq', ResourceType::CONTAINER)];
    $data = [new Constraint('type', 'eq', ResourceType::DATA_RESOURCE)];
    return [
      // A single resource (lws10-odrl-profile §8.1): itself alone.
      'asset, itself (data)' => [$asset('shared/a.txt'), 'shared/a.txt', TRUE],
      'asset, itself (container)' => [$asset('shared/'), 'shared/', TRUE],
      'asset, not what the container holds' => [$asset('shared/'), 'shared/a.txt', FALSE],
      'asset, not a container in it' => [$asset('shared/'), 'shared/deep/', FALSE],
      // "shared" and "shared/" are two resources, which may both exist.
      'asset, a data resource named as the container' => [$asset('shared'), 'shared/', FALSE],
      'asset, a container named as the data resource' => [$asset('notes/'), 'notes', FALSE],
      'asset, above' => [$asset('shared/a.txt'), 'shared/', FALSE],
      // The asset collection of a container (§8.2): it, and all below.
      'collection, the container' => [$collection('shared/'), 'shared/', TRUE],
      'collection, below' => [$collection('shared/'), 'shared/deep/b.txt', TRUE],
      'collection, below, a container' => [$collection('shared/'), 'shared/deep/', TRUE],
      'collection of the root' => [$collection(''), 'other/c.txt', TRUE],
      'collection of the root, the root' => [$collection(''), '', TRUE],
      'collection, beside' => [$collection('shared/'), 'private/d.txt', FALSE],
      'collection, a name that starts the same' => [$collection('shared/'), 'shared2/e.txt', FALSE],
      'collection, above' => [$collection('shared/deep/'), 'shared/', FALSE],
      'collection of a data resource named as a container above' => [$collection('shared'), 'shared/deep/b.txt', FALSE],
      // The storage URI is no container: the parser makes it the root's.
      'collection of the storage URI' => [[Target::collection(self::STORAGE)], 'other/c.txt', FALSE],
      // Refinements (§10), evaluated on each member, the container too.
      'containers in it' => [$collection('shared/', $container), 'shared/deep/', TRUE],
      'containers in it, the container' => [$collection('shared/', $container), 'shared/', TRUE],
      'containers in it, not data' => [$collection('shared/', $container), 'shared/a.txt', FALSE],
      'data in it' => [$collection('shared/', $data), 'shared/deep/b.txt', TRUE],
      'data in it, not the container' => [$collection('shared/', $data), 'shared/', FALSE],
      'data in it, not beside' => [$collection('shared/', $data), 'private/d.txt', FALSE],
      // Several targets: any of them.
      'several, the first' => [[...$asset('a.txt'), ...$collection('shared/')], 'a.txt', TRUE],
      'several, the second' => [[...$asset('a.txt'), ...$collection('shared/')], 'shared/b.txt', TRUE],
      'several, neither' => [[...$asset('a.txt'), ...$collection('shared/')], 'b.txt', FALSE],
      'several, a refined one and another' => [
        [...$collection('shared/', $container), ...$asset('shared/a.txt')],
        'shared/a.txt',
        TRUE,
      ],
      'none' => [[], 'shared/a.txt', FALSE],
      // As an unreadable stored target is read.
      'an empty target' => [[Target::asset('')], 'a.txt', FALSE],
    ];
  }

  /**
   * Tests actions and assignees.
   */
  public function testActionsAndAssignees(): void {
    $resource = self::resource('shared/a.txt', 'text/plain');
    $anonymous = RequestingAgent::anonymous();
    $carol = new RequestingAgent('https://id.example/carol', self::APP, 'https://as.example', 'jti');
    foreach (Action::cases() as $action) {
      $actions = $action === Action::Control ? Permission::ACTIONS : [$action->value];
      $this->assertSame($action !== Action::Control, PolicyEvaluator::permits(self::policy($actions), $action, self::bob(), $resource, self::NOW), $action->value);
      // Every other action.
      $others = array_values(array_diff(Permission::ACTIONS, [$action->value]));
      $this->assertFalse(PolicyEvaluator::permits(self::policy($others), $action, self::bob(), $resource, self::NOW), $action->value);
    }
    // Bob's policy is not carol's, nor anonymous'.
    $this->assertFalse(PolicyEvaluator::permits(self::policy(), Action::Read, $carol, $resource, self::NOW));
    $this->assertFalse(PolicyEvaluator::permits(self::policy(), Action::Read, $anonymous, $resource, self::NOW));
    // The public's applies to everyone; every authenticated agent's does not
    // apply to the anonymous.
    $public = self::policy(assignee: Permission::PUBLIC);
    $authenticated = self::policy(assignee: Permission::AUTHENTICATED);
    foreach ([self::bob(), $carol, $anonymous] as $agent) {
      $this->assertTrue(PolicyEvaluator::permits($public, Action::Read, $agent, $resource, self::NOW));
      $this->assertSame($agent->isAuthenticated(), PolicyEvaluator::permits($authenticated, Action::Read, $agent, $resource, self::NOW));
    }
  }

  /**
   * Tests constraints: the matrix of operands, operators and values.
   *
   * @param \Drupal\lws_authz\Policy\Constraint $constraint
   *   The constraint.
   * @param \Drupal\lws\Agent\RequestingAgent $agent
   *   The agent.
   * @param \Drupal\lws\Access\ResourceContext $resource
   *   The resource.
   * @param bool $holds
   *   Whether it holds.
   */
  #[DataProvider('constraintProvider')]
  public function testConstraints(Constraint $constraint, RequestingAgent $agent, ResourceContext $resource, bool $holds): void {
    $this->assertSame($holds, PolicyEvaluator::holds([$constraint], Action::Read, $agent, $resource, self::NOW));
  }

  /**
   * Data provider for testConstraints().
   *
   * @return array<string, array{\Drupal\lws_authz\Policy\Constraint, \Drupal\lws\Agent\RequestingAgent, \Drupal\lws\Access\ResourceContext, bool}>
   *   The constraint, agent, resource and whether it holds.
   */
  public static function constraintProvider(): array {
    $bob = self::bob();
    $anonymous = RequestingAgent::anonymous();
    $png = self::resource('shared/a.png', 'image/png', ['https://type.example/Photo']);
    $text = self::resource('shared/a.txt', 'text/plain; charset=utf-8', []);
    $missing = self::resource('shared/missing.png', NULL, NULL);
    $folder = self::resource('shared/', NULL, []);
    $other = 'https://other.example/id';
    $photo = 'https://type.example/Photo';
    $song = 'https://type.example/Song';
    $before = gmdate('Y-m-d\TH:i:s\Z', self::NOW - 60);
    $at = gmdate('Y-m-d\TH:i:s\Z', self::NOW);
    $after = gmdate('Y-m-d\TH:i:sP', self::NOW + 60);
    $unzoned = gmdate('Y-m-d\TH:i:s', self::NOW + 60);
    $c = static fn (string $left, string $operator, string|array $right): Constraint => new Constraint(
      $left,
      $operator,
      is_array($right) ? array_values(array_map('strval', $right)) : $right,
    );
    return [
      // The client.
      'client eq' => [$c('client', 'eq', self::APP), $bob, $png, TRUE],
      'client eq, another' => [$c('client', 'eq', $other), $bob, $png, FALSE],
      'client neq' => [$c('client', 'neq', $other), $bob, $png, TRUE],
      'client neq, its own' => [$c('client', 'neq', self::APP), $bob, $png, FALSE],
      'client isAnyOf' => [$c('client', 'isAnyOf', [$other, self::APP]), $bob, $png, TRUE],
      'client isAnyOf, none' => [$c('client', 'isAnyOf', [$other]), $bob, $png, FALSE],
      'client isNoneOf' => [$c('client', 'isNoneOf', [$other]), $bob, $png, TRUE],
      'client isNoneOf, its own' => [$c('client', 'isNoneOf', [self::APP]), $bob, $png, FALSE],
      'client, anonymous: unknown' => [$c('client', 'neq', $other), $anonymous, $png, FALSE],
      'client isAllOf: not an operator of client' => [$c('client', 'isAllOf', [self::APP]), $bob, $png, FALSE],
      // The format.
      'format eq' => [$c('format', 'eq', 'image/png'), $bob, $png, TRUE],
      'format eq, case' => [$c('format', 'eq', 'IMAGE/PNG'), $bob, $png, TRUE],
      'format eq, parameters' => [$c('format', 'eq', 'text/plain'), $bob, $text, TRUE],
      'format eq, another' => [$c('format', 'eq', 'image/jpeg'), $bob, $png, FALSE],
      'format neq' => [$c('format', 'neq', 'image/jpeg'), $bob, $png, TRUE],
      'format neq, its own' => [$c('format', 'neq', 'image/png'), $bob, $png, FALSE],
      'format isAnyOf' => [$c('format', 'isAnyOf', ['image/jpeg', 'image/png']), $bob, $png, TRUE],
      'format isNoneOf' => [$c('format', 'isNoneOf', ['image/jpeg']), $bob, $png, TRUE],
      'format isNoneOf, its own' => [$c('format', 'isNoneOf', ['image/png']), $bob, $png, FALSE],
      'format of a container: none' => [$c('format', 'neq', 'image/png'), $bob, $folder, FALSE],
      'format of nothing: unknown' => [$c('format', 'isNoneOf', ['image/jpeg']), $bob, $missing, FALSE],
      // The types.
      'type eq: includes' => [$c('type', 'eq', $photo), $bob, $png, TRUE],
      'type eq, the LWS class' => [$c('type', 'eq', ResourceType::DATA_RESOURCE), $bob, $png, TRUE],
      'type eq, another' => [$c('type', 'eq', $song), $bob, $png, FALSE],
      'type isAnyOf' => [$c('type', 'isAnyOf', [$song, $photo]), $bob, $png, TRUE],
      'type isAllOf' => [$c('type', 'isAllOf', [$photo, ResourceType::DATA_RESOURCE]), $bob, $png, TRUE],
      'type isAllOf, one missing' => [$c('type', 'isAllOf', [$photo, $song]), $bob, $png, FALSE],
      'type isNoneOf' => [$c('type', 'isNoneOf', [$song]), $bob, $png, TRUE],
      'type isNoneOf, its own' => [$c('type', 'isNoneOf', [$photo]), $bob, $png, FALSE],
      'type of nothing: unknown' => [$c('type', 'isNoneOf', [$song]), $bob, $missing, FALSE],
      'type neq: not an operator of type' => [$c('type', 'neq', $song), $bob, $png, FALSE],
      // The time.
      'dateTime lt' => [$c('dateTime', 'lt', $after), $bob, $png, TRUE],
      'dateTime lt, the end' => [$c('dateTime', 'lt', $at), $bob, $png, FALSE],
      'dateTime lteq, the end' => [$c('dateTime', 'lteq', $at), $bob, $png, TRUE],
      'dateTime lteq, past' => [$c('dateTime', 'lteq', $before), $bob, $png, FALSE],
      'dateTime gt' => [$c('dateTime', 'gt', $before), $bob, $png, TRUE],
      'dateTime gt, the start' => [$c('dateTime', 'gt', $at), $bob, $png, FALSE],
      'dateTime gteq, the start' => [$c('dateTime', 'gteq', $at), $bob, $png, TRUE],
      'dateTime gteq, future' => [$c('dateTime', 'gteq', $after), $bob, $png, FALSE],
      'dateTime eq' => [$c('dateTime', 'eq', $at), $bob, $png, TRUE],
      'dateTime without a time zone' => [$c('dateTime', 'lt', $unzoned), $bob, $png, FALSE],
      'dateTime not a date' => [$c('dateTime', 'lt', 'tomorrow'), $bob, $png, FALSE],
      'dateTime neq: not an operator of dateTime' => [$c('dateTime', 'neq', $before), $bob, $png, FALSE],
      // What cannot be evaluated.
      'purpose: no request states one' => [$c('purpose', 'eq', 'https://purpose.example/research'), $bob, $png, FALSE],
      'an unknown operand' => [$c('spatial', 'eq', 'https://place.example/'), $bob, $png, FALSE],
      'an unknown operator' => [$c('client', 'hasPart', self::APP), $bob, $png, FALSE],
      'an empty constraint, as an unreadable one is stored' => [$c('', '', ''), $bob, $png, FALSE],
    ];
  }

  /**
   * Tests that all constraints and all refinements must hold.
   *
   * A format constraint, as a policy stored before 15 December 2026 may
   * have, holds as a refinement would.
   */
  public function testAllConstraints(): void {
    $png = self::resource('shared/a.png', 'image/png');
    $client = new Constraint('client', 'eq', self::APP);
    $other = new Constraint('client', 'eq', 'https://other.example/id');
    $format = new Constraint('format', 'eq', 'image/png');
    $wrong = new Constraint('format', 'eq', 'image/jpeg');
    $refined = static fn (Constraint ...$refinements): array => [Target::collection(self::ROOT . 'shared/', array_values($refinements))];
    $this->assertTrue(PolicyEvaluator::permits(self::policy(constraints: [$client, $format]), Action::Read, self::bob(), $png, self::NOW));
    $this->assertFalse(PolicyEvaluator::permits(self::policy(constraints: [$client, $wrong]), Action::Read, self::bob(), $png, self::NOW));
    $this->assertTrue(PolicyEvaluator::permits(self::policy(['read'], $refined($format), [$client]), Action::Read, self::bob(), $png, self::NOW));
    $this->assertFalse(PolicyEvaluator::permits(self::policy(['read'], $refined($format), [$other]), Action::Read, self::bob(), $png, self::NOW));
    $this->assertFalse(PolicyEvaluator::permits(self::policy(['read'], $refined($format, $wrong), [$client]), Action::Read, self::bob(), $png, self::NOW));
  }

  /**
   * Tests constraints on writes, judged on what they would make.
   */
  public function testWrites(): void {
    $bob = self::bob();
    $photo = 'https://type.example/Photo';
    $png = new Constraint('format', 'eq', 'image/png');
    $isPhoto = new Constraint('type', 'eq', $photo);
    $folder = self::resource('shared/', NULL, []);

    // Create: the new resource's format and types, in the container.
    $newPng = $folder->withChange(new ResourceChange('image/png', [ResourceType::DATA_RESOURCE, $photo]));
    $newText = $folder->withChange(new ResourceChange('text/plain', [ResourceType::DATA_RESOURCE]));
    $newFolder = $folder->withChange(new ResourceChange(NULL, [ResourceType::CONTAINER]));
    $this->assertTrue(PolicyEvaluator::holds([$png, $isPhoto], Action::Create, $bob, $newPng, self::NOW));
    $this->assertFalse(PolicyEvaluator::holds([$png], Action::Create, $bob, $newText, self::NOW));
    $this->assertFalse(PolicyEvaluator::holds([$isPhoto], Action::Create, $bob, $newText, self::NOW));
    $this->assertFalse(PolicyEvaluator::holds([$png], Action::Create, $bob, $newFolder, self::NOW));
    $this->assertFalse(PolicyEvaluator::holds([$png], Action::Create, $bob, $folder, self::NOW));
    // Create is judged on the container, and the refinements of an asset
    // collection on what it creates (lws10-odrl-profile §5, §10): a single
    // container lets resources be created in it directly; a collection, in
    // it or any container below.
    $this->assertTrue(PolicyEvaluator::permits(self::policy(['create'], [Target::asset(self::ROOT . 'shared/')]), Action::Create, $bob, $newText, self::NOW));
    $this->assertFalse(PolicyEvaluator::permits(self::policy(['create'], [Target::asset(self::ROOT)]), Action::Create, $bob, $newText, self::NOW));
    $this->assertTrue(PolicyEvaluator::permits(self::policy(['create'], [Target::collection(self::ROOT)]), Action::Create, $bob, $newText, self::NOW));
    $this->assertFalse(PolicyEvaluator::permits(self::policy(['create'], [Target::asset(self::ROOT . 'shared/a.txt')]), Action::Create, $bob, $newText, self::NOW));
    $folders = [Target::collection(self::ROOT, [new Constraint('type', 'eq', ResourceType::CONTAINER)])];
    $this->assertTrue(PolicyEvaluator::permits(self::policy(['create'], $folders), Action::Create, $bob, $newFolder, self::NOW));
    $this->assertFalse(PolicyEvaluator::permits(self::policy(['create'], $folders), Action::Create, $bob, $newText, self::NOW));
    $pngs = [Target::collection(self::ROOT, [$png])];
    $this->assertTrue(PolicyEvaluator::permits(self::policy(['create'], $pngs), Action::Create, $bob, $newPng, self::NOW));
    $this->assertFalse(PolicyEvaluator::permits(self::policy(['create'], $pngs), Action::Create, $bob, $newText, self::NOW));

    // Modify: before and after.
    $existing = self::resource('shared/a.png', 'image/png', [$photo]);
    $this->assertTrue(PolicyEvaluator::holds([$png, $isPhoto], Action::Modify, $bob, $existing, self::NOW));
    $this->assertTrue(PolicyEvaluator::holds([$png], Action::Modify, $bob, $existing->withChange(new ResourceChange('image/png')), self::NOW));
    $this->assertFalse(PolicyEvaluator::holds([$png], Action::Modify, $bob, $existing->withChange(new ResourceChange('text/html')), self::NOW));
    $this->assertFalse(PolicyEvaluator::holds([$isPhoto], Action::Modify, $bob, $existing->withChange(new ResourceChange(types: [ResourceType::DATA_RESOURCE])), self::NOW));
    $stillPhoto = $existing->withChange(new ResourceChange(types: [ResourceType::DATA_RESOURCE, $photo]));
    $this->assertTrue(PolicyEvaluator::holds([$isPhoto], Action::Modify, $bob, $stillPhoto, self::NOW));
    // A linkset write, whose outcome is not known but for the LWS class.
    $unknown = $existing->withChange(new ResourceChange(typesUnknown: TRUE));
    $this->assertFalse(PolicyEvaluator::holds([$isPhoto], Action::Modify, $bob, $unknown, self::NOW));
    $this->assertTrue(PolicyEvaluator::holds([$png], Action::Modify, $bob, $unknown, self::NOW));
    $this->assertTrue(PolicyEvaluator::holds([new Constraint('type', 'eq', ResourceType::DATA_RESOURCE)], Action::Modify, $bob, $unknown, self::NOW));
    $either = new Constraint('type', 'isAnyOf', [ResourceType::CONTAINER, ResourceType::DATA_RESOURCE]);
    $this->assertTrue(PolicyEvaluator::holds([$either], Action::Modify, $bob, $unknown, self::NOW));
    $this->assertFalse(PolicyEvaluator::holds([new Constraint('type', 'eq', ResourceType::CONTAINER)], Action::Modify, $bob, $unknown, self::NOW));
    $this->assertFalse(PolicyEvaluator::holds([new Constraint('type', 'isAllOf', [ResourceType::DATA_RESOURCE, $photo])], Action::Modify, $bob, $unknown, self::NOW));
    // It might make the resource a song.
    $this->assertFalse(PolicyEvaluator::holds([new Constraint('type', 'isNoneOf', ['https://type.example/Song'])], Action::Modify, $bob, $unknown, self::NOW));
    // Of a resource that does not exist, nothing is known.
    $this->assertFalse(PolicyEvaluator::holds([new Constraint('type', 'eq', ResourceType::DATA_RESOURCE)], Action::Modify, $bob, self::resource('shared/missing', NULL, NULL)->withChange(new ResourceChange(typesUnknown: TRUE)), self::NOW));
  }

  /**
   * Tests the end a policy's time constraints give it.
   */
  public function testNotAfter(): void {
    $this->assertNull(self::policy()->notAfter());
    $policy = self::policy(constraints: [
      new Constraint('dateTime', 'gteq', '2026-01-01T00:00:00Z'),
      new Constraint('dateTime', 'lteq', '2026-06-01T00:00:00+02:00'),
      new Constraint('dateTime', 'lt', '2026-07-01T00:00:00Z'),
    ]);
    $this->assertSame(strtotime('2026-05-31T22:00:00Z'), $policy->notAfter());
  }

}
