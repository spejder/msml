<?php

declare(strict_types=1);

namespace MSML\Tests;

use Google\Client as GoogleClient;
use Google\Service\Directory;
use Google\Service\Directory\Member;
use Google\Service\Directory\Resource\Members;
use Google\Service\Exception as GoogleServiceException;
use MSML\MailingList\GoogleGroups;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * A GoogleGroups list that makes no calls to Google when it is created.
 */
class TestGoogleGroups extends GoogleGroups
{
    public static function create(string $listName, Directory $directory, BufferedOutput $output): self
    {
        // Skip the constructor, as it connects to Google.
        $list = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $list->listName = $listName;
        $list->directory = $directory;
        $list->output = $output;

        return $list;
    }

    public function callSubscribeWithDirectory(string $subscriber, GoogleServiceException $e): void
    {
        $this->subscribeWithDirectory($subscriber, $e);
    }
}

class GoogleGroupsTest extends TestCase
{
    protected BufferedOutput $output;

    protected function setUp(): void
    {
        $this->output = new BufferedOutput();
    }

    /**
     * Make a list where members->insert() runs the callback.
     *
     * @param callable(string, Member): mixed $insert
     */
    protected function makeList(callable $insert): TestGoogleGroups
    {
        $members = $this->createStub(Members::class);
        $members->method('insert')->willReturnCallback($insert);

        $directory = new Directory(new GoogleClient());
        $directory->members = $members;

        return TestGoogleGroups::create('list@example.com', $directory, $this->output);
    }

    protected function cloudIdentityError(): GoogleServiceException
    {
        return new GoogleServiceException('Error(2028): Permission denied for resource groups/abc', 403);
    }

    public function testDirectoryAddsMemberThatCloudIdentityRefused(): void
    {
        $calls = [];
        $list = $this->makeList(function (string $groupKey, Member $member) use (&$calls): Member {
            $calls[] = [$groupKey, $member->getEmail(), $member->getRole()];
            return $member;
        });

        $list->callSubscribeWithDirectory('someone@example.org', $this->cloudIdentityError());

        $this->assertSame([['list@example.com', 'someone@example.org', 'MEMBER']], $calls);
        $this->assertSame([], $list->getErrors());
    }

    public function testExistingMemberIsNotAnError(): void
    {
        $list = $this->makeList(function (): never {
            throw new GoogleServiceException('Member already exists.', 409);
        });

        $list->callSubscribeWithDirectory('someone@example.org', $this->cloudIdentityError());

        $this->assertSame([], $list->getErrors());
    }

    public function testRefusalFromBothApisIsAnError(): void
    {
        $list = $this->makeList(function (): never {
            throw new GoogleServiceException('Resource Not Found: memberKey', 404);
        });

        $list->callSubscribeWithDirectory('someone@example.org', $this->cloudIdentityError());

        $errors = $list->getErrors();
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('someone@example.org', $errors[0]);
        $this->assertStringContainsString('Error(2028)', $errors[0]);
        $this->assertStringContainsString('Resource Not Found', $errors[0]);
        $this->assertStringContainsString('someone@example.org', $this->output->fetch());
    }

    public function testOtherDirectoryErrorsStopTheSync(): void
    {
        $list = $this->makeList(function (): never {
            throw new GoogleServiceException('Backend Error', 500);
        });

        $this->expectException(GoogleServiceException::class);
        $list->callSubscribeWithDirectory('someone@example.org', $this->cloudIdentityError());
    }
}
