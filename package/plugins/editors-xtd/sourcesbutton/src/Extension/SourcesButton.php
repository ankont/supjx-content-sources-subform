<?php
namespace SuperSoft\Plugin\EditorsXtd\SourcesButton\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Editor\Button\Button;
use Joomla\CMS\Event\Editor\EditorButtonsSetupEvent;
use Joomla\CMS\Event\Plugin\AjaxEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;
use SuperSoft\Plugin\Content\Sources\Support\InlineConfig;
use SuperSoft\Plugin\Content\Sources\Support\InlineRenderer;
use SuperSoft\Plugin\Content\Sources\Support\EmailPreview;
use SuperSoft\Plugin\EditorsXtd\SourcesButton\Support\PreviewDependency;
use SuperSoft\Component\Smartbrowser\Administrator\Support\CollectionViewSupport;

final class SourcesButton extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return ['onEditorButtonsSetup' => 'onEditorButtonsSetup', 'onAjaxSourcesbutton' => 'onAjaxSourcesbutton'];
    }

    public function onEditorButtonsSetup(EditorButtonsSetupEvent $event): void
    {
        $app = Factory::getApplication();
        if (!$app->isClient('site') && !$app->isClient('administrator')) { return; }
        $this->loadAssets();
        $event->getButtonsRegistry()->add(new Button('sourcesbutton', [
            'text' => Text::_('PLG_EDITORSXTD_SOURCESBUTTON_LABEL'), 'icon' => 'list', 'action' => 'sourcesbutton:insert',
        ]));
    }

    public function loadAssets(): void
    {
        $this->loadLanguage();
        static $loaded = false;
        if ($loaded) { return; }
        $app = Factory::getApplication();
        $document = $app->getDocument();
        $assets = $document->getWebAssetManager();
        $stylesheet = (defined('JPATH_PUBLIC') ? JPATH_PUBLIC : JPATH_ROOT) . '/media/plg_editors-xtd_sourcesbutton/css/sourcesbutton.css';
        $styleVersion = (is_readable($stylesheet) ? hash_file('sha256', $stylesheet) : null) ?: 'auto';
        $moduleDirectory = dirname($stylesheet, 2) . '/js';
        $moduleVersion = self::moduleVersion($moduleDirectory);
        // Relative ESM imports do not inherit the entry script's query string.
        // Map every module URL through Joomla's native import map to one graph fingerprint.
        foreach (glob($moduleDirectory . '/*.js') ?: [] as $module) {
            $filename = basename($module);
            $assets->registerAndUseScript('plg.sources.module.' . $filename, 'plg_editors-xtd_sourcesbutton/' . $filename,
                ['version' => $moduleVersion, 'importmap' => true,
                    'importmapName' => Uri::root(true) . '/media/plg_editors-xtd_sourcesbutton/js/' . $filename]);
        }
        $assets->useStyle('fontawesome');
        $assets->usePreset('choicesjs')->useScript('webcomponent.field-fancy-select');
        $dependencies = ['editors', 'webcomponent.field-fancy-select'];
        if (ComponentHelper::isEnabled('com_smartbrowser')) {
            try {
                $app->bootComponent('com_smartbrowser');
                CollectionViewSupport::prepare($document);
                $assets->useScript('com_smartbrowser.picker');
                $document->addScriptOptions('com_smartbrowser.picker', ['url' => Uri::base() . 'index.php?option=com_smartbrowser&view=browser']);
                $dependencies[] = 'com_smartbrowser.collection';
                $dependencies[] = 'com_smartbrowser.picker';
            } catch (\Throwable $error) {
                \Joomla\CMS\Log\Log::add('Sources SmartBrowser: ' . $error->getMessage(), \Joomla\CMS\Log\Log::WARNING, 'sources');
            }
        }
        $keys = ['builder', 'insert', 'update', 'cancel', 'addBlock', 'addSources', 'title', 'sources', 'presentation', 'filters', 'showIntro',
            'tags', 'categories', 'limit', 'layout', 'separate', 'merged', 'display', 'expandAll', 'collapseAll', 'duplicate', 'copyBlock', 'pasteBlock', 'clipboardUnavailable', 'clipboardInvalid', 'delete', 'up', 'down', 'actions',
            'untitled', 'edit', 'settings', 'none', 'placeholder', 'list_manual', 'list_full', 'render', 'unavailable', 'invalid', 'conflict',
            'cards', 'details', 'list', 'icons', 'contents', 'advancedTags', 'advancedCategories', 'maximize', 'restore',
            'articles', 'selected', 'name', 'caption', 'type_articles', 'type_categories', 'type_tags', 'add_articles', 'add_categories', 'add_tags', 'addShort_articles', 'addShort_categories', 'addShort_tags', 'pasteShort', 'order', 'mergeOrdering', 'blockOrderingHint', 'blocks', 'global',
            'published-desc', 'published-asc', 'created-desc', 'created-asc', 'title-asc', 'title-desc', 'ordering-asc',
            'previewPermission', 'previewResponse', 'previewEmpty', 'previewNetwork', 'previewFailed', 'previewBudget', 'previewInvalid', 'previewDisabled', 'previewBlocks', 'previewSelectedArticles'];
        $i18n = [];
        require_once dirname(__DIR__, 4) . '/content/sources/src/Support/IntroUsage.php';
        \SuperSoft\Plugin\Content\Sources\Support\IntroUsage::register();
        $usageCapabilities = \SuperSoft\Plugin\Content\Sources\Support\IntroUsage::definitions();
        $app->getLanguage()->load('plg_content_sources', JPATH_ADMINISTRATOR);
        $usageLabels = [];
        foreach ($usageCapabilities as $definition) {
            foreach ([$definition['label'], ...array_column($definition['options'] ?? [], 'label')] as $label) { $usageLabels[$label] = Text::_($label); }
        }
        $keys = [...$keys, 'validationLimit', 'validationField', 'grouped', 'limitZero'];
        $keys = [...$keys, 'displaySettings', 'listOrganization', 'legacyGrouping', 'common', 'ordered', 'separate', 'headerScope', 'first', 'all',
            'hierarchyPreference', 'hierarchyHelp', 'specific', 'general', 'includeDescendants', 'tagMatch', 'any', 'tagFilter', 'categoryFilter', 'extraTagFilter', 'limitPerList', 'showCategoryDetails', 'showTagDetails', 'separateCategoryLists'];
        foreach (['Content', 'Email'] as $dependency) foreach (['Missing','Disabled','Restricted','PublicRequired','Unavailable','Incomplete'] as $status) { $keys[] = 'preview' . $dependency . $status; }
        foreach ($keys as $key) { $i18n[$key] = Text::_('PLG_EDITORSXTD_SOURCESBUTTON_INLINE_' . strtoupper(str_replace('-', '_', $key))); }
        $i18n['categoryHeaderHelp'] = Text::_('PLG_EDITORSXTD_SOURCESBUTTON_INLINE_CATEGORYHEADERHELP');
        $i18n['tagHeaderHelp'] = Text::_('PLG_EDITORSXTD_SOURCESBUTTON_INLINE_TAGHEADERHELP');
        foreach (['matchingArticles', 'matchingLimit', 'matchingEmpty', 'previewLoading'] as $key) {
            $i18n[$key] = Text::_('PLG_EDITORSXTD_SOURCESBUTTON_INLINE_' . strtoupper($key));
        }
        $contentParams = new Registry(PluginHelper::getPlugin('content', 'sources')->params ?? '');
        $defaultLimit = static function (string $key, int $fallback) use ($contentParams): int {
            $value = filter_var($contentParams->get($key, $fallback), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 500]]);
            return $value === false ? $fallback : $value;
        };
        $document->addScriptOptions('plg_editorsxtd_sourcesbutton.inline', [
            'defaultLimits' => ['block' => $defaultLimit('default_block_limit', 50), 'merged' => $defaultLimit('default_merged_limit', 100)],
            'usageCapabilities'=>$usageCapabilities, 'usageLabels'=>$usageLabels,
            'previewMode' => $this->params->get('editor_preview_mode', 'placeholder'),
            'badgeLabel' => $this->params->get('badge_label', '') ?: 'Sources',
            'ajaxUrl' => Uri::base() . 'index.php?option=com_ajax&plugin=sourcesbutton&group=editors-xtd&format=json',
            'csrfToken' => Session::getFormToken(),
            'contentCss' => Uri::root(true) . '/media/plg_editors-xtd_sourcesbutton/css/sourcesbutton.css?v=' . $styleVersion,
            'fontAwesomeUrl' => Uri::root(true) . '/media/system/css/joomla-fontawesome.min.css', 'i18n' => $i18n,
            'filterFields' => $this->filterFields(),
            'taxonomyEditor' => $this->params->get('taxonomy_editor', 'collection'),
            'editorSizeUrl' => ComponentHelper::isEnabled('com_smartbrowser') ? Uri::root(true) . '/media/com_smartbrowser/js/picker-size.js' : '',
        ]);
        $assets->registerAndUseStyle('plg.sources.inline', 'plg_editors-xtd_sourcesbutton/sourcesbutton.css', ['version' => $styleVersion]);
        $assets->registerAndUseScript('plg.sources.inline', 'plg_editors-xtd_sourcesbutton/sourcesbutton.js', ['version' => $moduleVersion], ['type' => 'module'], $dependencies);
        $loaded = true;
    }

    public static function moduleVersion(string $directory): string
    {
        $files = glob($directory . '/*.js') ?: []; sort($files, SORT_STRING);
        $hash = hash_init('sha256');
        foreach ($files as $file) { hash_update($hash, basename($file) . ':' . hash_file('sha256', $file) . "\n"); }
        return hash_final($hash);
    }

    private function filterFields(): array
    {
        try {
            $form = Form::getInstance('plg.sources.filters', '<form>
                <field name="tags" type="tag" multiple="true" custom="deny" mode="nested" remote-search="false" published="1"/>
                <field name="categories" type="category" extension="com_content" multiple="true" published="1" layout="joomla.form.field.list-fancy-select"/>
            </form>');
            return ['tags' => $form->getInput('tags', null, []), 'categories' => $form->getInput('categories', null, [])];
        } catch (\Throwable $error) {
            \Joomla\CMS\Log\Log::add('Sources filter fields: ' . $error->getMessage(), \Joomla\CMS\Log\Log::WARNING, 'sources');
            return [];
        }
    }

    public function onAjaxSourcesbutton(AjaxEvent $event): void
    {
        $event->addResult($this->previewResponse());
    }

    private function previewResponse(): array
    {
        $app = Factory::getApplication();
        $user = $app->getIdentity();
        if (!Session::checkToken('request') || $user->guest || (!$app->isClient('site') && !$app->isClient('administrator'))) {
            throw new \RuntimeException('Sources preview not authorised.', 403);
        }
        $allowed = false;
        foreach (['core.create', 'core.edit', 'core.edit.own'] as $action) {
            $allowed = $allowed || $user->authorise($action, 'com_content') || count($user->getAuthorisedCategories('com_content', $action)) > 0;
        }
        if (!$allowed) { throw new \RuntimeException('Sources preview not authorised.', 403); }
        $stage = 'bootstrap';
        try {
            $stage = 'validation';
            $presentation = $app->getInput()->post->getString('presentation', 'site');
            if (!in_array($presentation, ['site', 'email'], true)) { throw new \InvalidArgumentException('Invalid presentation context.'); }
            $stage = 'dependencies';
            $code = PreviewDependency::check('content', 'sources', $presentation === 'email');
            if ($code !== null) { return ['ok' => false, 'html' => '', 'code' => $code]; }
            $app->bootPlugin('sources', 'content');
            $stage = 'validation';
            $json = $app->getInput()->post->get('configuration', '', 'RAW');
            $config = InlineConfig::decode((string) $json);
            $mode = $app->getInput()->post->getCmd('mode', 'render');
            if (!in_array($mode, ['list_manual', 'list_full', 'render', 'matches'], true)) { throw new \InvalidArgumentException('Invalid preview mode.'); }
            if ($presentation === 'email') {
                $stage = 'dependencies';
                $code = PreviewDependency::check('newsletter', 'sourcesemail', true);
                if ($code !== null) { return ['ok' => false, 'html' => '', 'code' => $code]; }
                $stage = 'render';
                $result = EmailPreview::render($config, $mode);
                return ['ok' => true, 'html' => is_string($result) ? $result : '', 'styles' => [],
                    ...($mode === 'matches' ? ['articleIds' => $result] : []),
                    'presentation' => 'email', 'purpose' => 'preview', 'mode' => $mode,
                    'renderer' => $mode === 'render' ? 'EmailRenderer' : 'InlineRendererSummary'];
            }
            $plugin = PluginHelper::getPlugin('content', 'sources');
            $stage = 'render';
            $renderer = new InlineRenderer(new Registry($plugin->params ?? ''));
            if ($mode === 'matches') {
                return ['ok' => true, 'html' => '', 'presentation' => 'site', 'articleIds' => $renderer->matchingArticleIds($config)];
            }
            $html = $renderer->render($config, (object) ['id' => 0], $mode, 'preview');
            $styles = [];
            if (method_exists($app, 'getDocument')) {
                foreach ($app->getDocument()->getWebAssetManager()->getAssets('style', true) as $asset) {
                    $uri = $asset->getUri();
                    if ($uri !== '') { $styles[] = $uri; }
                }
            }
            return ['ok' => true, 'html' => $html, 'styles' => array_values(array_unique($styles)),
                'presentation' => 'site', 'purpose' => 'preview', 'mode' => $mode, 'renderer' => 'InlineRenderer'];
        } catch (\Throwable $error) {
            \Joomla\CMS\Log\Log::addLogger(['text_file' => 'sources.php'], \Joomla\CMS\Log\Log::ALL, ['sources']);
            \Joomla\CMS\Log\Log::add('Sources preview [' . $stage . ']: ' . $error->getMessage(), \Joomla\CMS\Log\Log::WARNING, 'sources');
            $budget = $stage === 'render' && ($presentation ?? 'site') === 'email'
                && in_array($error->getMessage(), ['sources.email.budget', 'sources.email.bytes', 'Email preview budget exceeded'], true);
            return ['ok' => false, 'html' => '', 'code' => $stage === 'validation' ? 'invalid_configuration' : ($budget ? 'email_budget' : 'render_failed')];
        }
    }
}
