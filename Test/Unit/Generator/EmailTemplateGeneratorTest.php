<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Generator;

use Magento\Email\Model\ResourceModel\Template as TemplateResource;
use Magento\Email\Model\Template;
use Magento\Email\Model\TemplateFactory;
use Magento\Framework\App\Config\Storage\WriterInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Generator\EmailTemplateGenerator;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\ContentHash;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\NullOutput;

class EmailTemplateGeneratorTest extends TestCase
{
    private const TEXT = '{{template config_path="design/email/header_template"}}<h1>sample_welcome</h1>'
        . '<p>Seeded override so per-view template assignment is visible and testable. Profile sample.</p>'
        . '{{template config_path="design/email/footer_template"}}';

    public function testRerunRefreshesSubjectOfUntouchedTemplate(): void
    {
        $stored = ContentHash::of(['subject' => 'Welcome to Hollin Yard Supply', 'text' => self::TEXT]);
        $template = $this->template('Welcome to Hollin Yard Supply');
        $template->expects(self::exactly(2))->method('setData')->willReturnSelf();

        $hashes = ['sample_welcome' => $stored];
        $this->rerun($template, $hashes, 'Welcome to Brandt Supply', true);

        self::assertSame(
            ContentHash::of(['subject' => 'Welcome to Brandt Supply', 'text' => self::TEXT]),
            $hashes['sample_welcome']
        );
    }

    public function testRerunLeavesAdminEditedTemplateAlone(): void
    {
        $stored = ContentHash::of(['subject' => 'Welcome to Hollin Yard Supply', 'text' => self::TEXT]);
        $template = $this->template('Welcome, friend');
        $template->expects(self::never())->method('setData');

        $hashes = ['sample_welcome' => $stored];
        $this->rerun($template, $hashes, 'Welcome to Brandt Supply', false);

        self::assertSame($stored, $hashes['sample_welcome']);
    }

    public function testRerunWithoutStoredHashLeavesDifferingTemplateAlone(): void
    {
        $template = $this->template('Welcome to Hollin Yard Supply');
        $template->expects(self::never())->method('setData');

        $hashes = ['sample_welcome' => null];
        $this->rerun($template, $hashes, 'Welcome to Brandt Supply', false);

        self::assertNull($hashes['sample_welcome']);
    }

    public function testRerunAdoptsHashWhenTemplateAlreadyMatches(): void
    {
        $template = $this->template('Welcome to Brandt Supply');
        $template->expects(self::never())->method('setData');

        $hashes = ['sample_welcome' => null];
        $this->rerun($template, $hashes, 'Welcome to Brandt Supply', false);

        self::assertSame(
            ContentHash::of(['subject' => 'Welcome to Brandt Supply', 'text' => self::TEXT]),
            $hashes['sample_welcome']
        );
    }

    /**
     * @param string $subject the subject the template holds in the database
     * @return Template&MockObject
     */
    private function template(string $subject): Template
    {
        $template = $this->createMock(Template::class);
        $template->method('getId')->willReturn('5');
        $template->method('getData')->willReturnMap([
            ['template_subject', null, $subject],
            ['template_text', null, self::TEXT],
        ]);

        return $template;
    }

    /**
     * @param Template&MockObject $template
     * @param array<string, string|null> $hashes label => stored content hash, written through
     * @param string $shippedSubject
     * @param bool $expectSave
     */
    private function rerun(Template $template, array &$hashes, string $shippedSubject, bool $expectSave): void
    {
        $factory = $this->createStub(TemplateFactory::class);
        $factory->method('create')->willReturn($template);
        $resource = $this->createMock(TemplateResource::class);
        $resource->expects($expectSave ? self::once() : self::never())->method('save');

        $tracker = $this->createMock(EntityTracker::class);
        $tracker->method('findEntityId')->willReturn('5');
        $tracker->expects(self::never())->method('record');
        $tracker->method('contentHash')->willReturnCallback(
            static fn (string $profile, string $type, string $key): ?string => $hashes[$key] ?? null
        );
        $tracker->method('saveContentHash')->willReturnCallback(
            static function (string $profile, string $type, string $key, string $hash) use (&$hashes): void {
                $hashes[$key] = $hash;
            }
        );

        $profile = new Profile([
            'code' => 'sample',
            'extras' => ['email_templates' => [['label' => 'sample_welcome', 'subject' => $shippedSubject]]],
        ], '/srv/seed/sample');
        $context = new RunContext('run-1', 1, $profile, '2026-01-01', new SeededRandom(1));

        (new EmailTemplateGenerator($factory, $resource, $this->createStub(WriterInterface::class), $tracker))
            ->generate($context, new NullOutput());
    }
}
