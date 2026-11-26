<?php

namespace MediaWiki\Extension\DiscussionTools\Tests;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\DiscussionTools\Hooks\HookUtils;
use MediaWiki\Page\Article;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\DiscussionTools\Hooks\PageHooks
 * @group Database
 */
class PageHooksTest extends MediaWikiIntegrationTestCase {

	use TempUserTestTrait;

	private function sharedAddEmptyStateSetup() {
		$subjectTitle = Title::newFromText( __METHOD__ );
		$talkTitle = Title::newFromText( 'Talk:' . __METHOD__ );

		// Fulfill conditions of HookUtils::shouldDisplayEmptyState
		if ( ExtensionRegistry::getInstance()->isLoaded( 'Liquid Threads' ) ) {
			$this->overrideConfigValue( 'LqtTalkPages', false );
		}
		$this->editPage( $subjectTitle, "" );

		// Sanity check, to avoid confusing error messages later if the test fails
		$this->assertTrue( $subjectTitle->exists() );
		$this->assertFalse( $talkTitle->exists() );

		return $talkTitle;
	}

	/**
	 * Build a viewer of the given type and context for viewing a talk page, simulating
	 * whether their session is persistent to match production behaviour.
	 *
	 * @param Title $talkTitle
	 * @param string $viewerType 'anon', 'temp' or 'registered'
	 * @param string $viewerIp Only used when $viewerType is 'anon'
	 * @param bool $persistentSession
	 * @param User|null $viewerUser Pass this when the viewer must be the same user who owns the talk page.
	 * @return RequestContext
	 */
	private function createViewerContext(
		Title $talkTitle,
		string $viewerType = 'anon',
		string $viewerIp = '192.0.2.1',
		bool $persistentSession = false,
		?User $viewerUser = null
	): RequestContext {
		switch ( $viewerType ) {
			case 'registered':
				$viewer = $viewerUser ?? $this->getTestUser()->getUser();
				break;
			case 'temp':
				if ( $viewerUser ) {
					$viewer = $viewerUser;
				} else {
					$this->enableAutoCreateTempUser();
					$viewer = $this->getServiceContainer()->getTempUserCreator()
						->create( null, new FauxRequest() )->getUser();
				}
				break;
			default:
				$viewer = $this->getServiceContainer()->getUserFactory()->newAnonymous( $viewerIp );
		}
		$context = new RequestContext();
		$context->setRequest( new FauxRequest() );
		$context->setTitle( $talkTitle );
		$context->setUser( $viewer );
		$context->setLanguage( $this->getServiceContainer()->getLanguageFactory()->getLanguage( 'qqx' ) );
		if ( $persistentSession ) {
			$context->getRequest()->getSession()->persist();
		}
		return $context;
	}

	/**
	 * Build the context for a user-talk-page empty-state scenario: creates the page's owner
	 * (and its talk page title), then the viewer, matching a row of provideUserTalkPageEmptyStateCases.
	 *
	 * @param string $ownerType 'registered', 'temp' or 'ip'
	 * @param string $ownerIp Only used when $ownerType is 'ip'
	 * @param string $viewerType 'anon', 'temp' or 'registered'
	 * @param string $viewerIp Only used when $viewerType is 'anon'
	 * @param bool $viewerIsOwner Whether the viewer is the same person as the page's owner
	 * @param bool $persistentSession
	 * @return RequestContext
	 */
	private function createUserTalkPageViewerContext(
		string $ownerType,
		string $ownerIp,
		string $viewerType,
		string $viewerIp,
		bool $viewerIsOwner,
		bool $persistentSession
	): RequestContext {
		switch ( $ownerType ) {
			case 'registered':
				$owner = $viewerIsOwner
					? $this->getTestUser()->getUser()
					: $this->getMutableTestUser()->getUser();
				$talkTitle = $owner->getTalkPage();
				break;
			case 'temp':
				$this->enableAutoCreateTempUser();
				$owner = $this->getServiceContainer()->getTempUserCreator()
					->create( null, new FauxRequest() )->getUser();
				$talkTitle = $owner->getTalkPage();
				break;
			default:
				$owner = null;
				$talkTitle = Title::makeTitle( NS_USER_TALK, $ownerIp );
		}

		return $this->createViewerContext(
			$talkTitle,
			$viewerType,
			$viewerIp,
			$persistentSession,
			$viewerIsOwner ? $owner : null
		);
	}

	// Use a fixed anonymous IP for ordinary empty-state tests.
	// Override it when the viewer's identity matters.
	private function sharedAddEmptyStateView( $talkTitle, string $viewerIp = '192.0.2.1' ) {
		$context = $this->createViewerContext( $talkTitle, 'anon', $viewerIp );
		// Sanity check, to avoid confusing error messages later if the test fails
		$this->assertTrue( HookUtils::shouldDisplayEmptyState( $context ) );

		$article = Article::newFromTitle( $talkTitle, $context );
		$article->view();

		$html = $context->getOutput()->getHTML();
		$this->assertSame(
			1,
			substr_count( $html, '(discussiontools-emptystate-desc' ),
			"Empty state message appears exactly once"
		);
		return $html;
	}

	public function testAddEmptyState_MissingPage() {
		$talkTitle = $this->sharedAddEmptyStateSetup();

		$this->sharedAddEmptyStateView( $talkTitle );
	}

	public function testMissingTalkPageOfArticleAllowsCacheForAnonymousViewer() {
		$this->overrideConfigValue( 'UseCdn', true );
		$talkTitle = $this->sharedAddEmptyStateSetup();
		$context = $this->createViewerContext( $talkTitle );
		$expectedCacheControl = 's-maxage=300, must-revalidate, max-age=0';

		$this->assertTrue( HookUtils::shouldDisplayEmptyState( $context ) );
		$article = Article::newFromTitle( $talkTitle, $context );
		$article->view();
		$output = $context->getOutput();
		$output->setCdnMaxage( 300 );
		$output->sendCacheControl();
		$this->assertSame(
			$expectedCacheControl,
			$context->getRequest()->response()->getHeader( 'Cache-Control' )
		);
	}

	/**
	 * @dataProvider provideUserTalkPageEmptyStateCases
	 */
	public function testMissingUserTalkPageEmptyState(
		string $ownerType,
		string $ownerIp,
		string $viewerType,
		string $viewerIp,
		bool $viewerIsOwner,
		bool $persistentSession,
		string $expectedMessageVariant,
		bool $expectedButtonPresent,
		string $expectedCacheControl
	) {
		$this->overrideConfigValue( 'UseCdn', true );

		$context = $this->createUserTalkPageViewerContext(
			$ownerType,
			$ownerIp,
			$viewerType,
			$viewerIp,
			$viewerIsOwner,
			$persistentSession
		);
		$talkTitle = $context->getTitle();
		$this->assertFalse( $talkTitle->exists() );

		$this->assertTrue( HookUtils::shouldDisplayEmptyState( $context ) );
		$article = Article::newFromTitle( $talkTitle, $context );
		$article->view();
		$output = $context->getOutput();
		$output->setCdnMaxage( 300 );
		$output->sendCacheControl();
		$this->assertSame(
			$expectedCacheControl,
			$context->getRequest()->response()->getHeader( 'Cache-Control' )
		);

		$html = $output->getHTML();
		$this->assertMatchesRegularExpression(
			'/\(discussiontools-emptystate-title-' . preg_quote( $expectedMessageVariant, '/' ) . '\)/',
			$html
		);
		$this->assertMatchesRegularExpression(
			'/\(discussiontools-emptystate-desc-' . preg_quote( $expectedMessageVariant, '/' ) . '[):]/',
			$html
		);
		$this->assertSame(
			$expectedButtonPresent,
			str_contains( $html, '(discussiontools-emptystate-button)' ),
			'Presence of the Start a discussion button'
		);
	}

	public static function provideUserTalkPageEmptyStateCases(): array {
		return [
			'registered owner, unlogged viewer' => [
				'ownerType' => 'registered',
				'ownerIp' => '',
				'viewerType' => 'anon',
				'viewerIp' => '192.0.2.1',
				'viewerIsOwner' => false,
				'persistentSession' => false,
				'expectedMessageVariant' => 'user',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 's-maxage=300, must-revalidate, max-age=0',
			],
			'registered owner, temp viewer' => [
				'ownerType' => 'registered',
				'ownerIp' => '',
				'viewerType' => 'temp',
				'viewerIp' => '',
				'viewerIsOwner' => false,
				'persistentSession' => true,
				'expectedMessageVariant' => 'user',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
			'registered owner, owner viewer' => [
				'ownerType' => 'registered',
				'ownerIp' => '',
				'viewerType' => 'registered',
				'viewerIp' => '',
				'viewerIsOwner' => true,
				'persistentSession' => true,
				'expectedMessageVariant' => 'self',
				'expectedButtonPresent' => false,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],

			'temp owner, unlogged viewer' => [
				'ownerType' => 'temp',
				'ownerIp' => '',
				'viewerType' => 'anon',
				'viewerIp' => '192.0.2.1',
				'viewerIsOwner' => false,
				'persistentSession' => false,
				'expectedMessageVariant' => 'user-temp',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 's-maxage=300, must-revalidate, max-age=0',
			],
			'temp owner, owner viewer' => [
				'ownerType' => 'temp',
				'ownerIp' => '',
				'viewerType' => 'temp',
				'viewerIp' => '',
				'viewerIsOwner' => true,
				'persistentSession' => true,
				'expectedMessageVariant' => 'self-temp',
				'expectedButtonPresent' => false,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
			'temp owner, registered viewer' => [
				'ownerType' => 'temp',
				'ownerIp' => '',
				'viewerType' => 'registered',
				'viewerIp' => '',
				'viewerIsOwner' => false,
				'persistentSession' => true,
				'expectedMessageVariant' => 'user-temp',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],

			'ip owner, own IPv4 without session' => [
				'ownerType' => 'ip',
				'ownerIp' => '192.0.2.1',
				'viewerType' => 'anon',
				'viewerIp' => '192.0.2.1',
				'viewerIsOwner' => true,
				'persistentSession' => false,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 's-maxage=300, must-revalidate, max-age=0',
			],
			'ip owner, own IPv4 with session' => [
				'ownerType' => 'ip',
				'ownerIp' => '192.0.2.1',
				'viewerType' => 'anon',
				'viewerIp' => '192.0.2.1',
				'viewerIsOwner' => true,
				'persistentSession' => true,
				'expectedMessageVariant' => 'self-anon',
				'expectedButtonPresent' => false,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
			'ip owner, other IPv4 without session' => [
				'ownerType' => 'ip',
				'ownerIp' => '192.0.2.1',
				'viewerType' => 'anon',
				'viewerIp' => '192.0.2.2',
				'viewerIsOwner' => false,
				'persistentSession' => false,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 's-maxage=300, must-revalidate, max-age=0',
			],
			'ip owner, other IPv4 with session' => [
				'ownerType' => 'ip',
				'ownerIp' => '192.0.2.1',
				'viewerType' => 'anon',
				'viewerIp' => '192.0.2.2',
				'viewerIsOwner' => false,
				'persistentSession' => true,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
			'ip owner, own IPv6 without session' => [
				'ownerType' => 'ip',
				'ownerIp' => '2001:DB8:0:0:0:0:0:1',
				'viewerType' => 'anon',
				'viewerIp' => '2001:DB8:0:0:0:0:0:1',
				'viewerIsOwner' => true,
				'persistentSession' => false,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 's-maxage=300, must-revalidate, max-age=0',
			],
			'ip owner, own IPv6 with session' => [
				'ownerType' => 'ip',
				'ownerIp' => '2001:DB8:0:0:0:0:0:1',
				'viewerType' => 'anon',
				'viewerIp' => '2001:DB8:0:0:0:0:0:1',
				'viewerIsOwner' => true,
				'persistentSession' => true,
				'expectedMessageVariant' => 'self-anon',
				'expectedButtonPresent' => false,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
			'ip owner, other IPv6 without session' => [
				'ownerType' => 'ip',
				'ownerIp' => '2001:DB8:0:0:0:0:0:1',
				'viewerType' => 'anon',
				'viewerIp' => '2001:DB8:0:0:0:0:0:2',
				'viewerIsOwner' => false,
				'persistentSession' => false,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 's-maxage=300, must-revalidate, max-age=0',
			],
			'ip owner, registered viewer' => [
				'ownerType' => 'ip',
				'ownerIp' => '192.0.2.1',
				'viewerType' => 'registered',
				'viewerIp' => '',
				'viewerIsOwner' => false,
				'persistentSession' => true,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
			'ip owner, temp viewer' => [
				'ownerType' => 'ip',
				'ownerIp' => '192.0.2.1',
				'viewerType' => 'temp',
				'viewerIp' => '',
				'viewerIsOwner' => false,
				'persistentSession' => true,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
		];
	}

	public function testAddEmptyState_ExistingPage() {
		$talkTitle = $this->sharedAddEmptyStateSetup();

		$this->editPage( $talkTitle, "" );
		$this->assertTrue( $talkTitle->exists() );

		$this->sharedAddEmptyStateView( $talkTitle );
	}

	public function testAddEmptyState_MissingPage_Talkpageheader() {
		$this->editPage( 'MediaWiki:Talkpageheader', 'TALKPAGEHEADER' );
		$talkTitle = $this->sharedAddEmptyStateSetup();

		$html = $this->sharedAddEmptyStateView( $talkTitle );
		$this->assertStringContainsString( '(talkpageheader)', $html );
	}

	public function testAddEmptyState_ExistingPage_Talkpageheader() {
		$this->editPage( 'MediaWiki:Talkpageheader', 'TALKPAGEHEADER' );
		$talkTitle = $this->sharedAddEmptyStateSetup();

		$this->editPage( $talkTitle, "" );
		$this->assertTrue( $talkTitle->exists() );

		$html = $this->sharedAddEmptyStateView( $talkTitle );
		$this->assertStringContainsString( '(talkpageheader)', $html );
	}

}
