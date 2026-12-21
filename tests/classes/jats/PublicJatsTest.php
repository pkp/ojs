<?php

/**
 * @file tests/classes/jats/PublicJatsTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PublicJatsTest
 *
 * @ingroup tests_classes_jats
 *
 * @see \PKP\jats\Repository
 *
 * @brief Tests which publications have a public JATS download.
 */

namespace APP\tests\classes\jats;

use APP\core\Application;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\jats\Repository;
use PKP\submissionFile\SubmissionFile;
use PKP\tests\DatabaseTestCase;

#[CoversClass(Repository::class)]
class PublicJatsTest extends DatabaseTestCase
{
    /** @var int[] */
    private array $publicationIds;

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();

        $this->publicationIds = DB::table('publications')->orderBy('publication_id')->limit(3)->pluck('publication_id')->all();
        $this->assertCount(3, $this->publicationIds);

        // The first two are public, the third is explicitly not
        DB::table('publication_settings')->where('setting_name', 'jatsPublicVisibility')->delete();
        foreach (['1', '1', '0'] as $i => $value) {
            DB::table('publication_settings')->insert([
                'publication_id' => $this->publicationIds[$i],
                'locale' => '',
                'setting_name' => 'jatsPublicVisibility',
                'setting_value' => $value,
            ]);
        }
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function getRepository(bool $canCreateDefaultJats): Repository
    {
        return new class ($canCreateDefaultJats) extends Repository {
            public function __construct(private bool $canCreate)
            {
            }

            protected function canCreateDefaultJats(): bool
            {
                return $this->canCreate;
            }
        };
    }

    private function addJatsFile(int $publicationId): void
    {
        $fileId = DB::table('files')->insertGetId(['path' => 'test/jats.xml', 'mimetype' => 'text/xml'], 'file_id');
        DB::table('submission_files')->insert([
            'submission_id' => DB::table('publications')->where('publication_id', $publicationId)->value('submission_id'),
            'file_id' => $fileId,
            'file_stage' => SubmissionFile::SUBMISSION_FILE_JATS,
            'assoc_type' => Application::ASSOC_TYPE_PUBLICATION,
            'assoc_id' => $publicationId,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }

    public function testOnlyRequestedPublicationsWithPublicJatsAreReturned(): void
    {
        [$public, $otherPublic, $notPublic] = $this->publicationIds;
        $repository = $this->getRepository(true);

        $this->assertEquals([$public, $otherPublic], $repository->getPublicJatsPublicationIds($this->publicationIds)->all());
        $this->assertEquals([$public], $repository->getPublicJatsPublicationIds([$public, $notPublic])->all());
        $this->assertEmpty($repository->getPublicJatsPublicationIds([]));
    }

    public function testUploadedFileIsNeededWithoutDefaultJats(): void
    {
        [, $publicWithFile, $notPublic] = $this->publicationIds;
        DB::table('submission_files')->where('file_stage', SubmissionFile::SUBMISSION_FILE_JATS)->delete();
        $this->addJatsFile($publicWithFile);
        $this->addJatsFile($notPublic);

        $this->assertEquals([$publicWithFile], $this->getRepository(false)->getPublicJatsPublicationIds($this->publicationIds)->all());
    }
}
