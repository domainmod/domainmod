<?php
/**
 * /tests/Unit/LayoutHelpersTest.php
 *
 * This file is part of DomainMOD, an open source domain and internet asset manager.
 * Copyright (c) 2010-2026 Greg Chetcuti <greg@chetcuti.com>
 *
 * Project: http://domainmod.org   Author: https://greg.ca
 *
 * DomainMOD is free software: you can redistribute it and/or modify it under the terms of the GNU General Public
 * License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later
 * version.
 *
 * DomainMOD is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
 * warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with DomainMOD. If not, see
 * http://www.gnu.org/licenses/.
 *
 */
//@formatter:off
namespace DomainMOD\Tests\Unit;

use DomainMOD\Layout;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/*
 * Layout's shared helpers for the design rework: linkButton(), factList(), modal() with its optional message and id,
 * page actions with a confirmation, and the report type switch's own values for the other types, and from 5.01.0 the
 * ones that post an action: postButton(), htmxTaskButton(), dangerZone(), and posted page actions. Page actions are kept
 * in static properties, so they're emptied before and after each test.
 */
class LayoutHelpersTest extends TestCase
{
    protected function setUp(): void
    {
        $this->clearPageActions();
    }

    protected function tearDown(): void
    {
        $this->clearPageActions();
        unset($_SESSION['s_csrf_token'], $_SESSION['s_read_only']);
    }

    public function testLinkButtonIsAnOutlineLinkByDefault()
    {
        $html = (new Layout())->linkButton('../', 'Go Back');

        $this->assertSame('<a class="btn btn-outline-secondary domainmod-css-button" href="../">Go Back</a>', $html);
        $this->assertStringNotContainsString('<button', $html);
    }

    public function testLinkButtonPrimaryIsTheSolidRedButton()
    {
        $html = (new Layout())->linkButton('add/', 'Add Domains', 'primary');

        $this->assertSame('<a class="btn btn-danger domainmod-css-button" href="add/">Add Domains</a>', $html);
    }

    public function testLinkButtonFallsBackToOutlineForAnUnknownVariant()
    {
        $this->assertStringContainsString('class="btn btn-outline-secondary domainmod-css-button"',
            (new Layout())->linkButton('x.php', 'X', 'danger'));
    }

    public function testLinkButtonEscapesItsLabelAndUrl()
    {
        $html = (new Layout())->linkButton('edit.php?a=1&b="2"', '<b>Tom & "Jerry"</b>');

        $this->assertStringContainsString('href="edit.php?a=1&amp;b=&quot;2&quot;"', $html);
        $this->assertStringContainsString('>&lt;b&gt;Tom &amp; &quot;Jerry&quot;&lt;/b&gt;</a>', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    public function testLinkButtonIconIsDecorativeAndUsesALogicalMargin()
    {
        $html = (new Layout())->linkButton('../', 'Go Back', 'secondary', 'bi-arrow-left');

        // me-1 is a logical margin, so the gap is on the correct side in right-to-left languages too
        $this->assertStringContainsString('><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Go Back</a>', $html);
    }

    public function testLinkButtonSetsTargetRelAndIdEscaped()
    {
        $html = (new Layout())->linkButton('https://example.com/', 'Help', 'secondary', '',
            array('target' => '_blank', 'rel' => 'noopener noreferrer', 'id' => 'a"b'));

        $this->assertSame('<a class="btn btn-outline-secondary domainmod-css-button" href="https://example.com/" target="_blank"'
            . ' rel="noopener noreferrer" id="a&quot;b">Help</a>', $html);
    }

    public function testFactListDrawsEachPairAsATermAndItsValue()
    {
        $html = (new Layout())->factList(array(
            array('label' => 'Registrar', 'value' => 'Namecheap'),
            array('label' => 'Fee', 'value' => '$10.00'),
        ));

        $this->assertSame('<dl class="domainmod-facts"><dt>Registrar</dt><dd>Namecheap</dd><dt>Fee</dt><dd>$10.00</dd></dl>',
            $html);
    }

    public function testFactListEscapesLabelsAndValues()
    {
        $html = (new Layout())->factList(array(array('label' => 'A & <B>', 'value' => '<script>alert("x")</script>')));

        $this->assertStringContainsString('<dt>A &amp; &lt;B&gt;</dt>', $html);
        $this->assertStringContainsString('<dd>&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;</dd>', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function testFactListIsolatesALeftToRightValue()
    {
        $html = (new Layout())->factList(array(array('label' => 'Domain', 'value' => 'example.com', 'ltr' => true),
            array('label' => 'Name', 'value' => 'Plain')));

        $this->assertStringContainsString('<dd><bdi dir="ltr">example.com</bdi></dd>', $html);
        $this->assertStringContainsString('<dd>Plain</dd>', $html);
    }

    public function testFactListEscapesAnIsolatedValue()
    {
        $html = (new Layout())->factList(array(array('label' => 'Domain', 'value' => '<i>x</i>.com', 'ltr' => true)));

        $this->assertStringContainsString('<bdi dir="ltr">&lt;i&gt;x&lt;/i&gt;.com</bdi>', $html);
    }

    public function testFactListLinkFollowsTheValueWithItsUrlAndLabelEscaped()
    {
        $html = (new Layout())->factList(array(array('label' => 'Inactive Domains', 'value' => '12',
            'url' => 'results.php?type=inactive&segid=3', 'link_label' => 'View <all>')));

        $this->assertSame('<dl class="domainmod-facts"><dt>Inactive Domains</dt><dd>12 <a href="results.php?type=inactive&amp;segid=3">'
            . 'View &lt;all&gt;</a></dd></dl>', $html);
    }

    // A landing card of links is a short menu in a row of landing tiles (Greg's choice, 2026-11-26): their width, an
    // icon, a level 3 title, and a description as theirs have (none when it's empty), then each link on its own line
    // with its own icon, its full name after its label for screen readers (so voice control finds it by its label), and
    // an arrow
    public function testLandingLinksIsAShortMenuAtATilesWidth()
    {
        if (!defined('WEB_ROOT')) define('WEB_ROOT', '');
        $html = (new Layout())->landingLinks('Costs by:', 'Domains & SSL <together>', array(array('/reporting/costs.php?group=month',
            'Month', 'All Costs by <Month>', 'bi-calendar3')), 'bi-pie-chart');

        $this->assertStringContainsString('<div class="col-12 col-sm-6 col-xl-3">', $html);
        $this->assertStringContainsString('<div class="card card-outline card-success h-100 mb-0">', $html);
        // The icon sits beside the title, on its first line's baseline (Greg's choice, 2026-11-27).
        $this->assertStringContainsString('<div class="d-flex align-items-baseline gap-2 mb-1">', $html);
        $this->assertStringContainsString('<i class="bi bi-pie-chart fs-4 text-success" aria-hidden="true"></i>', $html);
        $this->assertStringContainsString('<h3 class="h6 mb-0 domainmod-landing-title">Costs by:</h3>', $html);
        $this->assertStringContainsString('<div class="small text-body-secondary mb-1">Domains &amp; SSL &lt;together&gt;</div>', $html);
        // The links' px-2 is matched by the list's -0.5rem inline margin (domainmod-landing-links in base.css, read
        // with its comments removed), so the icons line up with the card's own icon.
        $this->assertStringContainsString('<div class="list-group list-group-flush small domainmod-landing-links">', $html);
        $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(dirname(__DIR__, 2) . '/css/base.css'));
        $this->assertMatchesRegularExpression('/(^|\})\s*\.domainmod-landing-links\s*\{\s*margin-inline:\s*-0\.5rem;\s*\}/', $css);
        // A long title breaks inside the card, in right-to-left pages too.
        $this->assertMatchesRegularExpression('/(^|\})\s*\.domainmod-landing-title\s*\{\s*overflow-wrap:\s*anywhere;\s*\}/', $css);
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/costs.php?group=month" class="list-group-item list-group-item-action d-flex align-items-center gap-2 px-2 py-1">'
            . '<i class="bi bi-calendar3 text-success" aria-hidden="true"></i><span>Month</span>'
            . '<span class="visually-hidden"> (All Costs by &lt;Month&gt;)</span>'
            . '<i class="bi bi-chevron-right ms-auto small text-body-secondary" aria-hidden="true"></i></a>', $html);
        $no_description = (new Layout())->landingLinks('Costs by:', '', array(), 'bi-pie-chart', 'success', 2);
        $this->assertStringContainsString('<h2 class="h6 mb-0 domainmod-landing-title">Costs by:</h2>', $no_description);
        $this->assertStringNotContainsString('text-body-secondary mb-1', $no_description);
    }

    // The arrows in a landing card of links point the other way in right-to-left languages, as every chevron does
    public function testChevronsFlipInRightToLeftLanguages()
    {
        $this->assertStringContainsString('[dir="rtl"] .bi-chevron-right::before,', file_get_contents(dirname(__DIR__, 2) . '/css/base.css'));
    }

    public function testFactListLinkCanStandWithoutAValue()
    {
        $html = (new Layout())->factList(array(array('label' => 'Report', 'url' => 'r.php', 'link_label' => 'Open')));

        $this->assertStringContainsString('<dd><a href="r.php">Open</a></dd>', $html);
    }

    public function testFactListLeavesOutEmptyPairsAndHalfLinks()
    {
        $html = (new Layout())->factList(array(
            array('label' => 'Empty', 'value' => ''),
            array('label' => 'Missing'),
            array('label' => 'Link without label', 'url' => 'x.php'),
            array('label' => 'Zero', 'value' => '0'),
        ));

        $this->assertSame('<dl class="domainmod-facts"><dt>Zero</dt><dd>0</dd></dl>', $html);
    }

    public function testFactListWithNothingToShowIsEmpty()
    {
        $this->assertSame('', (new Layout())->factList(array()));
        $this->assertSame('', (new Layout())->factList(array(array('label' => 'Empty', 'value' => ''))));
    }

    public function testFactListCanBeStacked()
    {
        $html = (new Layout())->factList(array(array('label' => 'A', 'value' => 'B')), true);

        $this->assertStringStartsWith('<dl class="domainmod-facts domainmod-facts-stacked">', $html);
    }

    #[RunInSeparateProcess]
    public function testFactListMarkupIsTheSameOnRightToLeftPages()
    {
        // The direction comes from the page's dir attribute and the CSS grid, so the markup doesn't change, and a
        // left-to-right value is still isolated
        define('DEFAULT_LANGUAGE', 'ar_SA.UTF-8');
        $layout = new Layout();
        $this->assertTrue($layout->isRtl());

        $this->assertSame('<dl class="domainmod-facts"><dt>Domain</dt><dd><bdi dir="ltr">example.com</bdi></dd></dl>',
            $layout->factList(array(array('label' => 'Domain', 'value' => 'example.com', 'ltr' => true))));
    }

    public function testModalKeepsTheDeleteQuestionAndIdByDefault()
    {
        $html = (new Layout())->modal('Delete Domain', 'example.com', 'delete.php?id=1', 'CANCEL', 'YES, DELETE');

        $this->assertStringContainsString('<div class="modal fade" id="myModal" tabindex="-1" aria-labelledby="myModalTitle" aria-hidden="true">', $html);
        $this->assertStringContainsString('<h4 class="modal-title" id="myModalTitle">Delete Domain</h4>', $html);
        $this->assertStringContainsString('<p>Are you sure you want to delete <strong>example.com</strong>?</p>', $html);
        // Its Yes button posts, with the session's token, since following a link never runs an action
        $this->assertStringContainsString('<form method="post" action="delete.php?id=1" class="d-inline"><input type="hidden" name="csrf_token" value="', $html);
        $this->assertMatchesRegularExpression('/<button type="submit" class="btn btn-danger">YES, DELETE<\/button>\s*<\/form>/', $html);
        $this->assertStringNotContainsString('<a href=', $html);
        $this->assertStringContainsString('>CANCEL</button>', $html);
    }

    public function testModalWithAMessageAndIdReplacesTheQuestionAndId()
    {
        $html = (new Layout())->modal('Clear Debug Log', 'unused', 'clear.php', 'CANCEL', 'CLEAR',
            'Clear every entry in the debug log?', 'domainmod-confirm-1');

        $this->assertStringContainsString('id="domainmod-confirm-1" tabindex="-1" aria-labelledby="domainmod-confirm-1Title"', $html);
        $this->assertStringContainsString('<h4 class="modal-title" id="domainmod-confirm-1Title">Clear Debug Log</h4>', $html);
        $this->assertStringContainsString('<p>Clear every entry in the debug log?</p>', $html);
        $this->assertStringNotContainsString('unused', $html);
        $this->assertStringNotContainsString('myModal', $html);
    }

    public function testModalEscapesItsId()
    {
        $html = (new Layout())->modal('T', 'x', 'u', 'L', 'R', '', 'a"b');

        $this->assertStringContainsString('id="a&quot;b"', $html);
        $this->assertStringContainsString('aria-labelledby="a&quot;bTitle"', $html);
    }

    public function testPageActionsWithoutAConfirmationAreUnchangedLinks()
    {
        $layout = new Layout();
        $layout->addPageAction('Export', 'index.php?export_data=1', 'bi-download');

        $this->assertSame('<div class="domainmod-page-actions d-flex flex-wrap align-items-center gap-2" role="group" aria-label="Page actions">'
            . '<a class="btn btn-outline-secondary btn-sm" href="index.php?export_data=1"><i class="bi bi-download me-1" aria-hidden="true"></i>Export</a>'
            . '</div>', $layout->renderPageActions());
    }

    public function testAConfirmedPageActionIsAButtonThatOpensItsConfirmation()
    {
        $layout = new Layout();
        $layout->addPageAction('Export', 'index.php?export_data=1', 'bi-download');
        $layout->addPageAction('Clear Debug Log', '../maintenance/clear-log.php?a=1&token=abc', 'bi-trash',
            array('confirm' => 'Clear every entry in the debug log?', 'id' => 'clear-log'));
        $html = $layout->renderPageActions();

        // The button is in the actions' group, and the confirmation follows the group
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal"'
            . ' data-bs-target="#domainmod-confirm-2" id="clear-log"><i class="bi bi-trash me-1" aria-hidden="true"></i>Clear Debug Log</button></div>', $html);
        $this->assertStringContainsString('<div class="modal fade" id="domainmod-confirm-2"', $html);
        $this->assertStringContainsString('<h4 class="modal-title" id="domainmod-confirm-2Title">Clear Debug Log</h4>', $html);
        $this->assertStringContainsString('<p>Clear every entry in the debug log?</p>', $html);
        // Only the Yes button posts to the URL, escaped once
        $this->assertStringContainsString('<form method="post" action="../maintenance/clear-log.php?a=1&amp;token=abc" class="d-inline">', $html);
        $this->assertMatchesRegularExpression('/<button type="submit" class="btn btn-danger">CLEAR DEBUG LOG<\/button>/', $html);
        $this->assertStringNotContainsString('<a class="btn btn-outline-secondary btn-sm" href="../maintenance/clear-log.php', $html);
        $this->assertStringNotContainsString('myModal', $html);
    }

    public function testAConfirmedPageActionIgnoresTargetAndRel()
    {
        $layout = new Layout();
        $layout->addPageAction('Clear', 'clear.php', 'bi-trash', array('confirm' => 'Clear it?', 'target' => '_blank',
            'rel' => 'noopener'));
        $html = $layout->renderPageActions();

        $this->assertStringNotContainsString(' target=', $html);
        $this->assertStringNotContainsString(' rel=', $html);
        $this->assertStringContainsString('<form method="post" action="clear.php" class="d-inline">', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger">CLEAR</button>', $html);
    }

    public function testAConfirmationCanSetItsTitleAndButtonAndEscapesThem()
    {
        $layout = new Layout();
        $layout->addPageAction('Rebuild', 'rebuild.php', 'bi-arrow-repeat', array('confirm' => array(
            'message' => 'Rebuild <now> & "later"?', 'title' => 'Rebuild <DW>', 'button' => 'Yes, rebuild')));
        $html = $layout->renderPageActions();

        $this->assertStringContainsString('<h4 class="modal-title" id="domainmod-confirm-1Title">Rebuild &lt;DW&gt;</h4>', $html);
        $this->assertStringContainsString('<p>Rebuild &lt;now&gt; &amp; &quot;later&quot;?</p>', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger">YES, REBUILD</button>', $html);
    }

    public function testAConfirmationWithoutAQuestionNeverAsksAboutADelete()
    {
        $layout = new Layout();
        $layout->addPageAction('Rebuild', 'rebuild.php', 'bi-arrow-repeat', array('confirm' => array('title' => 'Rebuild DW')));
        $html = $layout->renderPageActions();

        $this->assertStringContainsString('<p>Rebuild DW</p>', $html);
        $this->assertStringNotContainsString('delete', $html);
    }

    public function testCardActionsAreANamedGroupWithoutThePageHeaderClass()
    {
        $layout = new Layout();
        $layout->addPageAction('Export', 'ssl/index.php?export_data=1', 'bi-download');

        $this->assertSame('<div class="d-flex flex-wrap align-items-center gap-2" role="group" aria-label="SSL Queue &lt;actions&gt;">'
            . '<a class="btn btn-outline-secondary btn-sm" href="ssl/index.php?export_data=1"><i class="bi bi-download me-1" aria-hidden="true"></i>Export</a>'
            . '</div>', $layout->renderCardActions('SSL Queue <actions>'));
    }

    public function testCardActionsAreEmptiedOnceDrawn()
    {
        $layout = new Layout();
        $layout->setPageAddAction('Add Domains', 'add/');
        $layout->addPageAddMenuItem('Add Domains Without an API', 'add/rdap.php', 'bi-list-check');
        $layout->addPageAction('Export Domains', 'index.php?export_data=1', 'bi-download');
        $first = $layout->renderCardActions('Domain Queue actions');

        $this->assertStringContainsString('Add Domains Without an API', $first);
        $this->assertStringContainsString('Export Domains', $first);

        // The next card starts afresh, and so does the page header
        $layout->setPageAddAction('Add SSL Certificates', 'add/ssl.php');
        $second = $layout->renderCardActions('SSL Queue actions');
        $this->assertStringContainsString('Add SSL Certificates', $second);
        $this->assertStringNotContainsString('Add Domains', $second);
        $this->assertStringNotContainsString('dropdown-toggle', $second);
        $this->assertSame('', $layout->renderPageActions());
        $this->assertSame('', $layout->renderCardActions('Nothing'));
    }

    public function testConfirmationsStayUniqueAcrossCardsAndThePageHeader()
    {
        $layout = new Layout();
        $layout->addPageAction('Clear Completed', 'index.php', 'bi-check2-all', array('confirm' => 'Clear the domains?', 'fields' => array('really_clear' => '1')));
        $layout->addPageAction('Export Domains', 'index.php?export_data=1', 'bi-download');
        $domains = $layout->renderCardActions('Domain Queue actions');
        $layout->addPageAction('Clear Completed', 'ssl/index.php', 'bi-check2-all', array('confirm' => 'Clear the hosts?', 'fields' => array('really_clear' => '1')));
        $ssl = $layout->renderCardActions('SSL Queue actions');
        $layout->addPageAction('Clear Log', 'clear.php', 'bi-trash', array('confirm' => 'Clear the log?'));
        $page = $layout->renderPageActions();

        $this->assertStringContainsString('data-bs-target="#domainmod-confirm-1"', $domains);
        $this->assertStringContainsString('<div class="modal fade" id="domainmod-confirm-1"', $domains);
        $this->assertStringContainsString('data-bs-target="#domainmod-confirm-3"', $ssl);
        $this->assertStringContainsString('<div class="modal fade" id="domainmod-confirm-3"', $ssl);
        $this->assertStringNotContainsString('id="domainmod-confirm-1"', $ssl);
        $this->assertStringContainsString('<form method="post" action="ssl/index.php" class="d-inline">', $ssl);
        $this->assertStringContainsString('name="really_clear" value="1">', $ssl);
        $this->assertStringContainsString('data-bs-target="#domainmod-confirm-4"', $page);
        $this->assertStringContainsString('<div class="modal fade" id="domainmod-confirm-4"', $page);
        $this->assertStringContainsString('class="domainmod-page-actions d-flex', $page);
    }

    // The report type switch's fifth argument: the selected button keeps the page's own values, and the other types get
    // these instead (the cost reports). Without it, every button gets the page's values, as before.
    public function testTheReportTypeSwitchCanGiveTheOtherTypesTheirOwnValues()
    {
        if (!defined('WEB_ROOT')) define('WEB_ROOT', '');
        $layout = new Layout();
        $html = $layout->reportTypeSwitch('costs', 'domains', array('group' => 'tld', 'daterange' => '2026-06-30 - 2026-01-01'),
            true, array('group' => 'tld'));
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/domains/costs.php?group=tld&amp;daterange=2026-06-30+-+2026-01-01" class="btn btn-sm btn-danger active" aria-current="true">Domains</a>', $html);
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/ssl/costs.php?group=category" class="btn btn-sm btn-outline-secondary">SSL Certificates</a>', $html);
        $this->assertStringNotContainsString('2026-06-30+-+2026-01-01" class="btn btn-sm btn-outline-secondary"', $html);

        $this->assertSame($layout->reportTypeSwitch('renewals', 'ssl', array('days' => 60), true),
            $layout->reportTypeSwitch('renewals', 'ssl', array('days' => 60), true, null));
        $this->assertStringContainsString('<a href="' . WEB_ROOT . '/reporting/domains/upcoming-renewals.php?days=60" class="btn btn-sm btn-outline-secondary">Domains</a>',
            $layout->reportTypeSwitch('renewals', 'ssl', array('days' => 60), true));
    }

    // Following a link never runs an action (5.01.0), so every helper that runs one draws a form posting the token
    private function asUser($read_only)
    {
        $_SESSION['s_csrf_token'] = 'tok<&>';
        $_SESSION['s_read_only'] = $read_only ? '1' : '0';
    }

    public function testAConfirmationPostsTheTokenAndItsFieldsEscaped()
    {
        $this->asUser(false);
        $html = (new Layout())->modal('Delete', 'x', 'edit.php?a=1&b="2"', 'NO', 'YES', '', 'myModal', array('del' => '1', 'note' => '<b>"x"</b>'));

        $this->assertStringContainsString('<form method="post" action="edit.php?a=1&amp;b=&quot;2&quot;" class="d-inline"><input type="hidden" name="csrf_token" value="tok&lt;&amp;&gt;">', $html);
        $this->assertStringContainsString('name="del" value="1"', $html);
        $this->assertStringContainsString('name="note" value="&lt;b&gt;&quot;x&quot;&lt;/b&gt;"', $html);
        $this->assertStringNotContainsString('<a href', $html);
    }

    public function testTheDangerZonePostsDelAndItsFieldsAndIsHiddenFromReadOnlyUsers()
    {
        $this->asUser(false);
        ob_start();
        (new Layout())->dangerZone('Fee', 'Shared', 'hosting-fee.php?hosting_id=7&fee_id=12', 'Delete this fee', 'Gone.', 2, array('fee_id' => '12'));
        $html = ob_get_clean();
        $this->assertStringContainsString('<h2 class="h3 mt-5">Danger Zone</h2>', $html);
        $this->assertStringContainsString('<form method="post" action="hosting-fee.php?hosting_id=7&amp;fee_id=12" class="d-inline">', $html);
        $this->assertStringContainsString('name="del" value="1"', $html);
        $this->assertStringContainsString('name="fee_id" value="12"', $html);
        $this->assertStringNotContainsString('del=1', $html);

        $this->asUser(true);
        ob_start();
        (new Layout())->dangerZone('Fee', 'Shared', 'hosting-fee.php?fee_id=12', 'Delete this fee', 'Gone.');
        $this->assertSame('', ob_get_clean());
    }

    public function testAPostButtonInEachVariant()
    {
        $this->asUser(false);
        $layout = new Layout();
        $this->assertSame('<form method="post" action="checks.php" class="d-inline"><input type="hidden" name="csrf_token" value="tok&lt;&amp;&gt;">'
            . '<button type="submit" class="btn btn-danger domainmod-css-button">Upgrade &lt;now&gt;</button></form>',
            $layout->postButton('checks.php', 'Upgrade <now>', 'primary'));
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-secondary domainmod-css-button"><i class="bi bi-trash me-1" aria-hidden="true"></i>Reset</button>',
            $layout->postButton('reset.php', 'Reset', 'secondary', 'bi-trash'));
        $custom = $layout->postButton('x.php', 'Go', 'secondary', '', array('a' => 'b'), array('id' => 'go-1', 'class' => 'nav-link w-100'));
        $this->assertStringContainsString('<button type="submit" class="nav-link w-100" id="go-1">Go</button>', $custom);
        $this->assertStringContainsString('<input type="hidden" class="form-control" name="a" value="b">', $custom);
    }

    public function testAnHtmxTaskButtonPostsAndEscapes()
    {
        $this->asUser(false);
        $html = (new Layout())->htmxTaskButton('run.php', 'Run <it>', '#task-3', 'outerHTML', 'spin-3', ' class="btn btn-sm" data-domainmod-refocus', array('id' => '3'), 'bi-play-fill');

        $this->assertStringStartsWith('<form method="post" action="run.php" class="d-inline" hx-post="run.php" hx-target="#task-3" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#spin-3">', $html);
        $this->assertStringContainsString('<input type="hidden" name="csrf_token" value="tok&lt;&amp;&gt;">', $html);
        $this->assertStringContainsString('name="id" value="3"', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-sm" data-domainmod-refocus><i class="bi bi-play-fill me-1" aria-hidden="true"></i>Run &lt;it&gt;</button>', $html);
        $this->assertStringNotContainsString('hx-get', $html);
        // Without a class it looks like an inline link
        $this->assertStringContainsString('<button type="submit" class="btn btn-link p-0 align-baseline">Send</button>',
            (new Layout())->htmxTaskButton('send.php', 'Send', '#r', 'innerHTML', 's'));
    }

    public function testAPostedPageActionPostsItsFields()
    {
        $this->asUser(false);
        $layout = new Layout();
        $layout->addPageAction('Hide Inactive', '/settings/toggles/inactive-assets/', 'bi-eye-slash',
            array('post' => true, 'fields' => array('display_inactive' => '0'), 'read_only_ok' => true));
        $layout->addPageAction('Disable All', 'update.php', 'bi-toggle-on', array('confirm' => 'Disable every task?', 'fields' => array('a' => 'da')));
        $html = $layout->renderPageActions();

        $this->assertStringContainsString('<form method="post" action="/settings/toggles/inactive-assets/" class="d-inline">', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-secondary btn-sm"><i class="bi bi-eye-slash me-1" aria-hidden="true"></i>Hide Inactive</button>', $html);
        $this->assertStringContainsString('name="display_inactive" value="0"', $html);
        $this->assertStringContainsString('<form method="post" action="update.php" class="d-inline">', $html);
        $this->assertStringContainsString('name="a" value="da"', $html);
        $this->assertStringNotContainsString('<a ', $html);
    }

    public function testReadOnlyUsersGetOnlyThePostedActionsMarkedForThem()
    {
        $this->asUser(true);
        $layout = new Layout();
        $layout->addPageAction('Export', 'index.php?export_data=1', 'bi-download');
        $layout->addPageAction('Show Inactive', '/settings/toggles/inactive-assets/', 'bi-eye',
            array('post' => true, 'fields' => array('display_inactive' => '1'), 'read_only_ok' => true));
        $layout->addPageAction('Retry Failed', 'ssl/index.php', 'bi-arrow-repeat', array('post' => true, 'fields' => array('really_retry' => '1')));
        $layout->addPageAction('Clear Completed', 'index.php', 'bi-check2-all', array('confirm' => 'Clear?'));
        $html = $layout->renderPageActions();

        $this->assertStringContainsString('Export', $html);
        $this->assertStringContainsString('Show Inactive', $html);
        $this->assertStringNotContainsString('Retry Failed', $html);
        $this->assertStringNotContainsString('Clear Completed', $html);
    }

    private function clearPageActions()
    {
        $reflection = new \ReflectionClass(Layout::class);
        $reflection->setStaticPropertyValue('page_actions', array());
        $reflection->setStaticPropertyValue('page_add_action', null);
        $reflection->setStaticPropertyValue('page_add_menu', array());
        $reflection->setStaticPropertyValue('card_action_count', 0);
    }

} //@formatter:on
