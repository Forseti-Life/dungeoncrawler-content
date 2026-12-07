<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\CampaignSubjectRegistryService;
use Drupal\dungeoncrawler_content\Service\FactionGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;
use Drupal\dungeoncrawler_content\Service\InstitutionLibraryService;
use Drupal\dungeoncrawler_content\Service\InstitutionNormalizationService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Covers narrative-need-driven campaign faction generation.
 *
 * @group dungeoncrawler_content
 * @group social
 */
class FactionGenerationServiceTest extends UnitTestCase {

  public function testNormalizeNarrativeNeedRequestRequiresReasonAndCharacteristics(): void {
    $service = new FactionGenerationService(
      $this->createMock(Connection::class),
      new InstitutionNormalizationService(),
      $this->createMock(CampaignSubjectRegistryService::class),
      $this->canonicalGeneration(),
    );
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Explain why an existing faction cannot satisfy this narrative need.');
    $service->normalizeNarrativeNeedRequest(42, ['label' => 'Wharf Consortium']);
  }

  public function testGenerateFactionDraftBuildsGenerationContract(): void {
    $service = new FactionGenerationService(
      $this->createMock(Connection::class),
      new InstitutionNormalizationService(),
      $this->createMock(CampaignSubjectRegistryService::class),
      $this->canonicalGeneration(),
    );
    $draft = $service->generateFactionDraft($service->normalizeNarrativeNeedRequest(42, [
      'label' => 'Wharf Consortium',
      'whyExistingFactionIsInsufficient' => 'The scene needs a dockside union.',
      'publicFace' => 'Dock labor union',
      'ideologyTags' => 'solidarity, mercantile leverage',
      'methodTags' => ['strikes', 'bribery'],
    ]));
    $this->assertSame('Wharf Consortium', $draft['canonicalLabel']);
    $this->assertSame('wharf-consortium', $draft['canonicalSlug']);
    $this->assertSame('institution_organization_wharf-consortium', $draft['librarySubjectId']);
    $this->assertSame('generated-wharf-consortium-seed', $draft['seedProfile']['profile_key']);
    $this->assertSame('mutable', $draft['membershipModel']['default_mutability']);
    $this->assertSame(['solidarity', 'mercantile leverage'], $draft['requestedCharacteristics']['ideology_tags']);
    $this->assertSame(['strikes', 'bribery'], $draft['requestedCharacteristics']['method_tags']);
  }

  public function testGeneratedFactionIsCampaignOnlyAndExistingCampaignStateWins(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_subject_registry} (id INTEGER PRIMARY KEY, campaign_id INTEGER, subject_id TEXT, subject_kind TEXT, subject_domain TEXT, subject_key TEXT, display_name TEXT, normalized_label TEXT, entity_ref TEXT, source_asset_type TEXT, source_asset_id TEXT, status TEXT, metadata_json TEXT, created INTEGER, changed INTEGER)');
    $relationships = $this->createMock(RelationshipManagerService::class);
    $relationships->method('isRelationshipStorageReady')->willReturn(FALSE);
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->expects($this->never())->method('ensureRecord');
    $library->expects($this->never())->method('chain');
    $registry = new CampaignSubjectRegistryService($db, new InstitutionNormalizationService(), $relationships, $library);
    $service = new FactionGenerationService($db, new InstitutionNormalizationService(), $registry, $this->canonicalGeneration());
    $request = [
      'label' => 'Wharf Consortium',
      'whyExistingFactionIsInsufficient' => 'The scene needs a dockside union.',
      'publicFace' => 'Dock labor union',
    ];
    $first = $service->createOrReuseFactionForNeed(42, $request);
    $this->assertTrue($first['created']);
    $this->assertSame('institution_organization_wharf-consortium', $first['campaignSubjectId']);
    $row = $registry->loadInstitutionSubject(42, $first['campaignSubjectId']);
    $this->assertNull($row['source_asset_type']);
    $this->assertNull($row['source_asset_id']);
    $metadata = json_decode($row['metadata_json'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('A project-authored faction generated through the canonical core.', $metadata['summary']);
    $db->update('dc_campaign_subject_registry')->fields(['metadata_json' => '{"summary":"Campaign edit"}'])->condition('campaign_id', 42)->execute();
    $again = $service->createOrReuseFactionForNeed(42, $request);
    $this->assertFalse($again['created']);
    $this->assertSame('Campaign edit', json_decode($registry->loadInstitutionSubject(42, $first['campaignSubjectId'])['metadata_json'], TRUE, 512, JSON_THROW_ON_ERROR)['summary']);
    $this->assertTrue($service->createOrReuseFactionForNeed(43, $request)['created']);
  }

  public function testGenerateFactionDraftHardFailsWithoutCanonicalCore(): void {
    $service = new FactionGenerationService(
      $this->createMock(Connection::class),
      new InstitutionNormalizationService(),
      $this->createMock(CampaignSubjectRegistryService::class),
    );
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('runtime_generation_failed');
    $service->generateFactionDraft([
      'canonical_slug' => 'missing-core',
      'canonical_label' => 'Missing Core',
      'library_subject_id' => 'institution_organization_missing-core',
    ]);
  }

  private function canonicalGeneration(): CanonicalGenerationService {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1788888888);
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    return new CanonicalGenerationService(
      new class {
        public function invokeModelDirect(string $prompt, string $module, string $operation, array $metadata, array $options): array {
          return [
            'success' => TRUE,
            'response' => json_encode([
              'summary' => 'A project-authored faction generated through the canonical core.',
              'proxyRoles' => ['representative'],
            ], JSON_UNESCAPED_SLASHES),
            'model_id' => 'fixture-model',
            'provider' => 'fixture-provider',
            'finish_reason' => 'stop',
            'reasoning_tokens' => 0,
          ];
        }
      },
      $time,
      $factory
    );
  }

}
