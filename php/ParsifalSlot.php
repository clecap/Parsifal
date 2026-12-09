<?php

/**
 * Records in slot "parsifal" of every stored page the sha256 of MediaWiki:ParsifalTemplate/amsmath at the time of storing.
 *
 * MediaWiki 1.43 offers no hook to add a slot to the revision being saved: the slots are fixed before MultiContentSave runs.
 * Hence, after a save, a follow-up revision is stored which only sets slot "parsifal"; all other slots are inherited unchanged.
 * EditPage only changes the main slot and inherits slot "parsifal", so follow-up revisions only appear when the template changed.
 */

use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Revision\SlotRoleRegistry;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\User;
use MediaWiki\Storage\EditResult;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\TextContent;
use MediaWiki\Html\Html;
use MediaWiki\Output\OutputPage;
use Wikimedia\Rdbms\IDBAccessObject;


class ParsifalSlot {

  const SLOT     = "parsifal";                    // slot role holding the template hash
  const TEMPLATE = "ParsifalTemplate/amsmath";    // template page in NS_MEDIAWIKI whose hash is recorded
  const USER     = "Parsifal";                    // system user storing the follow-up revision


  /**
   * MediaWikiServices hook: define the slot role SLOT, holding plain text and not shown when viewing a page.
   *
   * @param MediaWikiServices $services the service container, just being set up
   * @return void
   */
  public static function onMediaWikiServices ( MediaWikiServices $services ) {
    $services->addServiceManipulator ( 'SlotRoleRegistry', static function ( SlotRoleRegistry $registry ) {   // the registry is built on first use, so manipulate it then
      if ( !$registry->isDefinedRole ( self::SLOT ) ) { $registry->defineRoleWithModel ( self::SLOT, CONTENT_MODEL_TEXT, [ 'display' => 'none' ] ); }   // a second definition would throw
    } );
  }


  /**
   * Compute the sha256 of the current raw text of the template page, read from the primary database so that a just saved template is seen.
   *
   * @return string|null hex encoded sha256, or null if the template page does not exist or has no main content
   */
  public static function templateHash () {
    $title = Title::makeTitle ( NS_MEDIAWIKI, self::TEMPLATE );
    $rev   = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionByTitle ( $title, 0, IDBAccessObject::READ_LATEST );   // 0: current revision
    if ( !$rev ) { return null; }                                                               // template page does not exist
    $content = $rev->getContent ( SlotRecord::MAIN, RevisionRecord::RAW );
    return $content ? hash ( 'sha256', $content->serialize () ) : null;
  }


  /**
   * Return the hash recorded in slot SLOT of a revision.
   *
   * @param RevisionRecord|null $rev the revision to inspect
   * @return string|null the recorded hash, or null if the revision has no such slot
   */
  public static function recordedHash ( ?RevisionRecord $rev ) {
    if ( !$rev || !$rev->hasSlot ( self::SLOT ) ) { return null; }
    $content = $rev->getContent ( self::SLOT, RevisionRecord::RAW );
    return $content ? trim ( $content->serialize () ) : null;
  }


  /**
   * PageSaveComplete hook: if slot SLOT of the stored revision does not hold the current template hash, schedule a follow-up revision setting it.
   * Deferred, since this hook runs inside the atomic database section of the first save. The follow-up revision triggers this hook again, finds the hash in place and stops.
   *
   * @param WikiPage       $wikiPage       the page which was stored
   * @param UserIdentity   $user           the user who stored it
   * @param string         $summary        edit summary
   * @param int            $flags          EDIT_* flags of the save
   * @param RevisionRecord $revisionRecord the revision just stored
   * @param EditResult     $editResult     information about the kind of edit
   * @return void
   */
  public static function onPageSaveComplete ( $wikiPage, UserIdentity $user, string $summary, int $flags, RevisionRecord $revisionRecord, EditResult $editResult ) {
    $hash = self::templateHash ();
    if ( $hash === null )                                   { wfDebugLog ( 'Parsifal', "ParsifalSlot: no MediaWiki:" . self::TEMPLATE . ", no hash recorded" ); return; }
    if ( self::recordedHash ( $revisionRecord ) === $hash ) { return; }   // up to date, in particular after our own follow-up revision

    $title = Title::castFromPageIdentity ( $wikiPage );   // keep only the title; a fresh WikiPage is made in the deferred update
    DeferredUpdates::addCallableUpdate ( static function () use ( $title ) { self::recordHash ( $title ); } );
  }


  /**
   * Store a follow-up revision of a page which sets slot SLOT to the current template hash; all other slots are inherited unchanged.
   *
   * @param Title $title the page to update
   * @return void
   */
  private static function recordHash ( Title $title ) {
    $hash = self::templateHash ();                                    // recompute, the template might have changed meanwhile
    if ( $hash === null ) { return; }

    $sysUser = User::newSystemUser ( self::USER, [ 'steal' => true ] );   // steal: turns an existing normal account of this name into the system user
    if ( !$sysUser ) { wfDebugLog ( 'Parsifal', "ParsifalSlot: could not obtain system user " . self::USER ); return; }

    $updater = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle ( $title )->newPageUpdater ( $sysUser );
    $parent  = $updater->grabParentRevision ();                                   // current revision from the primary database, also the edit conflict token
    if ( !$parent || self::recordedHash ( $parent ) === $hash ) { return; }      // page vanished, or a concurrent save already recorded the hash

    $updater->setContent ( self::SLOT, new TextContent ( $hash ) );
    $updater->saveRevision ( CommentStoreComment::newUnsavedComment ( "Parsifal: record hash of MediaWiki:" . self::TEMPLATE ), EDIT_UPDATE | EDIT_MINOR | EDIT_SUPPRESS_RC | EDIT_INTERNAL );   // minor, hidden from recent changes
    $status = $updater->getStatus ();
    if ( !$status->isOK () ) { wfDebugLog ( 'Parsifal', "ParsifalSlot: saving hash for " . $title->getPrefixedText () . " failed: " . $status ); }   // e.g. edit conflict; the next save retries
  }


  /**
   * Classify a recorded hash against the current template hash.
   *
   * @param string|null $recorded hash recorded in the page, null if none
   * @param string|null $current  hash of the current template, null if the template is missing
   * @return string one of "none" (nothing recorded), "current" (recorded equals current), "outdated" (recorded differs from current)
   */
  private static function state ( ?string $recorded, ?string $current ) {
    if ( $recorded === null ) { return "none"; }
    return ( $recorded === $current ) ? "current" : "outdated";
  }


  /**
   * BeforePageDisplay hook: show the recorded template hash of the displayed revision as page indicator, top right.
   * Done here and not in the parser, so the parser cache cannot freeze the current/outdated state.
   *
   * @param OutputPage $out  the page being output
   * @param Skin       $skin the skin in use
   * @return void
   */
  public static function onBeforePageDisplay ( OutputPage $out, $skin ) {
    if ( !$out->isArticle () || !$out->getRevisionId () ) { return; }   // only page views, including oldid views; not edit, history, special pages

    $rev      = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById ( $out->getRevisionId () );
    $recorded = self::recordedHash ( $rev );
    if ( $recorded === null ) { return; }                                // nothing recorded, no indicator

    $state   = self::state ( $recorded, self::templateHash () );
    $tooltip = $out->msg ( "parsifal-hash-tooltip-$state", "MediaWiki:" . self::TEMPLATE, $recorded )->text ();   // messages: parsifal-hash-tooltip-current, parsifal-hash-tooltip-outdated
    $html    = Html::element ( 'span', [ 'class' => "parsifal-hash parsifal-hash-$state", 'title' => $tooltip ], substr ( $recorded, 0, 8 ) );   // short hash, full hash in the tooltip

    $out->setIndicators ( [ 'parsifal-hash' => $html ] );
    $out->addModuleStyles ( [ 'ext.Parsifal.slot' ] );
  }


  /**
   * InfoAction hook: add a section "Parsifal" to action=info with the recorded hash of the current revision, the current template hash and their relation.
   *
   * @param IContextSource $context  context of the info action
   * @param array          $pageInfo sections of the info page, each a list of [label, value]; string values are raw HTML
   * @return void
   */
  public static function onInfoAction ( $context, &$pageInfo ) {
    $title = $context->getTitle ();
    if ( !$title || !$title->exists () ) { return; }

    $rev      = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionByTitle ( $title );   // current revision
    $recorded = self::recordedHash ( $rev );
    $current  = self::templateHash ();
    $state    = self::state ( $recorded, $current );
    $none     = $context->msg ( 'parsifal-info-nohash' );

    $pageInfo['header-parsifal'] = [                                                       // section heading from message pageinfo-header-parsifal
      [ $context->msg ( 'parsifal-info-recorded', "MediaWiki:" . self::TEMPLATE ), $recorded !== null ? Html::element ( 'code', [], $recorded ) : $none ],
      [ $context->msg ( 'parsifal-info-current',  "MediaWiki:" . self::TEMPLATE ), $current  !== null ? Html::element ( 'code', [], $current  ) : $none ],
      [ $context->msg ( 'parsifal-info-state' ),                                     $context->msg ( "parsifal-info-state-$state" ) ],   // messages: parsifal-info-state-none, -current, -outdated
    ];
  }

}
