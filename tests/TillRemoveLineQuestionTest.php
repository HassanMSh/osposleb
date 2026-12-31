<?php

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Covers the shop-only remove-line question markup and translations.
 *
 * @internal
 */
final class TillRemoveLineQuestionTest extends CIUnitTestCase
{
    /**
     * Includes the question only when register.php renders the shop till.
     */
    public function testQuestionViewIsIncludedOnlyForShopTill(): void
    {
        $registerView = file_get_contents(APPPATH . 'Views/sales/register.php');

        $this->assertNotFalse($registerView);
        $this->assertStringContainsString("<?= \$restaurant_till ? '' : view('sales/remove_line_question') ?>", $registerView);
        $this->assertStringContainsString("<?= \$restaurant_till ? '' : view('sales/quick_categories_script') . view('sales/change_helper_keep_script') . view('sales/remove_line_question_script') ?>", $registerView);
    }

    /**
     * Keeps a direct delete link off the shop till, because opening it in a new tab would skip the question.
     */
    public function testOnlyTheRestaurantTillHasADirectDeleteLink(): void
    {
        $registerView = file_get_contents(APPPATH . 'Views/sales/register.php');

        $this->assertNotFalse($registerView);
        $this->assertSame(1, substr_count($registerView, 'anchor("{$controller_name}/deleteItem/'));
        $this->assertMatchesRegularExpression(
            '~<\?php if \(\$restaurant_till\) \{ \?>\s*<\?= anchor\("\{\$controller_name\}/deleteItem/[^\n]*\n\s*<\?php \} else \{ \?>\s*<button type="button" class="cart-delete-button"~',
            $registerView,
        );
    }

    /**
     * Keeps outside clicks and keyboard dismissal disabled on the question.
     */
    public function testQuestionModalCannotCloseFromBackdropOrBootstrapKeyboard(): void
    {
        $modalView = file_get_contents(APPPATH . 'Views/sales/remove_line_question.php');
        $this->assertNotFalse($modalView);
        $this->assertSame(1, preg_match('/<div\b(?=[^>]*\bid="remove_line_question")[^>]*>/s', $modalView, $modalTag));
        $this->assertStringContainsString('data-backdrop="static"', $modalTag[0]);
        $this->assertStringContainsString('data-keyboard="false"', $modalTag[0]);
    }

    /**
     * Keeps the question and cancel labels available in each supported sales language.
     */
    public function testQuestionLabelsExistInSupportedLanguages(): void
    {
        foreach (['en', 'ar-LB', 'ar-EG'] as $locale) {
            $translations       = require APPPATH . 'Language/' . $locale . '/Sales.php';
            $commonTranslations = require APPPATH . 'Language/' . $locale . '/Common.php';

            $this->assertArrayHasKey('remove_line_question', $translations, $locale);
            $this->assertArrayHasKey('remove_line_cancel', $translations, $locale);
            $this->assertArrayHasKey('remove', $commonTranslations, $locale);
        }
    }
}
