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
	 * Build a request context for the given talk page and IP/user, simulating
	 * whether their session is persistent to match production behaviour.
	 */
	private function createViewerContext(
		Title $talkTitle,
		string $reqIp,
		?User $viewerUser = null,
		bool $persistentSession = false
	): RequestContext {
		$viewerUser ??= $this->getServiceContainer()->getUserFactory()->newAnonymous( $reqIp );

		$req = new FauxRequest();
		$req->setIP( $reqIp );
		$context = new RequestContext();
		$context->setRequest( $req );
		$context->setTitle( $talkTitle );
		$context->setUser( $viewerUser );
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
	 * @param string $talkpage Placholder 'registered' or 'temp', or literal name (e.g. IP)
	 * @param ?string $userType Placeholder 'registered' or 'temp', or null for anon (by reqIP)
	 * @param string $reqIp
	 * @param bool $persistentSession
	 * @return RequestContext
	 */
	private function createUserTalkPageViewerContext(
		string $talkpage,
		?string $userType,
		string $reqIp,
		bool $persistentSession
	): RequestContext {
		if ( $userType === 'temp' || $talkpage === 'temp' ) {
			$this->enableAutoCreateTempUser();
		}

		$viewerIsOwner = ( $userType === $talkpage );

		switch ( $userType ) {
			case 'registered':
				$user = $this->getTestUser()->getUser();
				break;
			case 'temp':
				$user = $this->getServiceContainer()->getTempUserCreator()
					->create( null, new FauxRequest() )->getUser();
				break;
			default:
				$user = null;
		}

		switch ( $talkpage ) {
			case 'registered':
				$owner = $viewerIsOwner
					? $user
					: $this->getMutableTestUser()->getUser();
				$talkTitle = $owner->getTalkPage();
				break;
			case 'temp':
				$owner = $viewerIsOwner
					? $user
					: $this->getServiceContainer()->getTempUserCreator()
						->create( null, new FauxRequest() )->getUser();
				$talkTitle = $owner->getTalkPage();
				break;
			default:
				$talkTitle = Title::makeTitle( NS_USER_TALK, $talkpage );
		}

		return $this->createViewerContext(
			$talkTitle,
			$reqIp,
			$user,
			$persistentSession
		);
	}

	// Use a fixed anonymous IP for ordinary empty-state tests.
	// Override it when the viewer's identity matters.
	private function sharedAddEmptyStateView( $talkTitle, string $reqIp = '192.0.2.1' ) {
		$context = $this->createViewerContext( $talkTitle, $reqIp );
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
		$context = $this->createViewerContext( $talkTitle, '192.0.2.1' );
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
		string $talkpage,
		?string $userType,
		string $reqIp,
		bool $persistentSession,
		string $expectedMessageVariant,
		bool $expectedButtonPresent,
		string $expectedCacheControl
	) {
		$this->overrideConfigValue( 'UseCdn', true );

		$context = $this->createUserTalkPageViewerContext(
			$talkpage,
			$userType,
			$reqIp,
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
			'registered owner, anon viewer' => [
				'talkpage' => 'registered',
				'userType' => null,
				'reqIp' => '192.0.2.1',
				'persistentSession' => false,
				'expectedMessageVariant' => 'user',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 's-maxage=300, must-revalidate, max-age=0',
			],
			'registered owner, temp viewer' => [
				'talkpage' => 'registered',
				'userType' => 'temp',
				'reqIp' => '192.0.2.1',
				'persistentSession' => true,
				'expectedMessageVariant' => 'user',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
			'registered owner, owner viewer' => [
				'talkpage' => 'registered',
				'userType' => 'registered',
				'reqIp' => '192.0.2.1',
				'persistentSession' => true,
				'expectedMessageVariant' => 'self',
				'expectedButtonPresent' => false,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],

			'temp owner, anon viewer' => [
				'talkpage' => 'temp',
				'userType' => null,
				'reqIp' => '192.0.2.1',
				'persistentSession' => false,
				'expectedMessageVariant' => 'user-temp',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 's-maxage=300, must-revalidate, max-age=0',
			],
			'temp owner, owner viewer' => [
				'talkpage' => 'temp',
				'userType' => 'temp',
				'reqIp' => '192.0.2.1',
				'persistentSession' => true,
				'expectedMessageVariant' => 'self-temp',
				'expectedButtonPresent' => false,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
			'temp owner, registered viewer' => [
				'talkpage' => 'temp',
				'userType' => 'registered',
				'reqIp' => '192.0.2.1',
				'persistentSession' => true,
				'expectedMessageVariant' => 'user-temp',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],

			'ip owner, own IPv4 without session' => [
				'talkpage' => '192.0.2.1',
				'userType' => null,
				'reqIp' => '192.0.2.1',
				'persistentSession' => false,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 's-maxage=300, must-revalidate, max-age=0',
			],
			'ip owner, own IPv4 with session' => [
				'talkpage' => '192.0.2.1',
				'userType' => null,
				'reqIp' => '192.0.2.1',
				'persistentSession' => true,
				'expectedMessageVariant' => 'self-anon',
				'expectedButtonPresent' => false,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
			'ip owner, other IPv4 without session' => [
				'talkpage' => '192.0.2.1',
				'userType' => null,
				'reqIp' => '192.0.2.2',
				'persistentSession' => false,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 's-maxage=300, must-revalidate, max-age=0',
			],
			'ip owner, other IPv4 with session' => [
				'talkpage' => '192.0.2.1',
				'userType' => null,
				'reqIp' => '192.0.2.2',
				'persistentSession' => true,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
			'ip owner, own IPv6 without session' => [
				'talkpage' => '2001:DB8:0:0:0:0:0:1',
				'userType' => null,
				'reqIp' => '2001:DB8:0:0:0:0:0:1',
				'persistentSession' => false,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 's-maxage=300, must-revalidate, max-age=0',
			],
			'ip owner, own IPv6 with session' => [
				'talkpage' => '2001:DB8:0:0:0:0:0:1',
				'userType' => null,
				'reqIp' => '2001:DB8:0:0:0:0:0:1',
				'persistentSession' => true,
				'expectedMessageVariant' => 'self-anon',
				'expectedButtonPresent' => false,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
			'ip owner, other IPv6 without session' => [
				'talkpage' => '2001:DB8:0:0:0:0:0:1',
				'userType' => null,
				'reqIp' => '2001:DB8:0:0:0:0:0:2',
				'persistentSession' => false,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 's-maxage=300, must-revalidate, max-age=0',
			],
			'ip owner, registered viewer' => [
				'talkpage' => '192.0.2.1',
				'userType' => 'registered',
				'reqIp' => '',
				'persistentSession' => true,
				'expectedMessageVariant' => 'user-anon',
				'expectedButtonPresent' => true,
				'expectedCacheControl' => 'private, must-revalidate, max-age=0',
			],
			'ip owner, temp viewer' => [
				'talkpage' => '192.0.2.1',
				'userType' => 'temp',
				'reqIp' => '192.0.2.1',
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
