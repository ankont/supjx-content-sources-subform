<?php
namespace SuperSoft\Plugin\Content\Sources\Support;

use Joomla\CMS\Factory;
use Joomla\CMS\Layout\FileLayout;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\User\User;
use Joomla\Component\Fields\Administrator\Helper\FieldsHelper;
use SuperSoft\Component\Smartbrowser\Administrator\Support\SelectionFieldSupport;
use SuperSoft\Component\Smartbrowser\Administrator\Support\SelectionOutputRenderer;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;
use Joomla\String\StringHelper;

final class InlineRenderer
{
    private $db;
    private $app;
    private static int $remainingItems = 2000;
    private static array $embedded = [];
    private static array $renderingItems = [];
    private static int $contentsPreviewDepth = 0;
    private static int $renderDepth = 0;
    private static int $introductionDepth = 0;

    public static function isContentsPreview(): bool { return self::$contentsPreviewDepth > 0; }

    public function __construct(private Registry $params, private bool $publicOnly = false, private int $queryLimit = InlineConfig::MAX_ITEMS)
    {
        $this->queryLimit = max(1, min(InlineConfig::MAX_ITEMS, $queryLimit));
        $this->app = Factory::getApplication();
        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
    }

    public function render(array $config, object $article, string $mode = 'render', string $purpose = 'output'): string
    {
        if (self::isContentsPreview()) { return ''; }
        self::$renderDepth++;
        try {
            return $this->renderContainer($config, $article, $mode, $purpose);
        } finally { self::$renderDepth--; }
    }

    private function renderContainer(array $config, object $article, string $mode, string $purpose): string
    {
        $blocks = $this->resolveBlocks($config, $mode);
        if (!$blocks) { return ''; }
        $html = '';
        foreach ($blocks as $block) {
            $prepared = $this->prepareOutput($block['items'], [(int) ($article->id ?? 0), $purpose]);
            if (!$prepared && ($mode === 'render' || $block['items'])) { continue; }
            $visibility = $this->params->get('show_unavailable', '');
            $showUnavailable = $prepared ? SelectionOutputRenderer::showUnavailable($visibility) : false;
            if ($prepared && !$showUnavailable && !array_filter($prepared, static fn($entry) => !self::unavailable($entry))) { continue; }
            $start = strlen($html); $introHtml = '';
            $tag = (string) $this->params->get('heading_tag', 'h2');
            if (!in_array($tag, ['h2', 'h3', 'h4', 'h5', 'div', 'none'], true)) { $tag = 'h2'; }
            if ($block['title'] !== '' && $tag !== 'none') {
                $class = trim((string) $this->params->get('heading_class', '')) ?: 'sources-heading jl-h4 jl-margin-bottom';
                $html .= '<' . $tag . ' class="' . self::escape($class) . '">' . self::escape($block['title']) . '</' . $tag . '>';
            }
            if ($mode === 'render') {
                foreach ($block['introductions'] ?? [] as $intro) {
                    $introHtml .= $this->introduction($intro, $article, $purpose, $block['layout'], $config['display']);
                }
            }
            $layout = $block['layout'];
            $html .= '<div class="sources-' . ($mode !== 'render' || $layout === 'list' ? 'list' : ($layout === 'contents' ? 'contents' : 'grid'))
                . ($mode === 'render' ? ' sources-layout--' . $layout : '') . '">';
            if ($mode !== 'render') { $html .= '<ul class="sources-preview-list">'; }
            foreach ($block['items'] as $item) {
                if ($mode !== 'render') {
                    $entry = $prepared['article:' . $item->id] ?? null;
                    if ($entry === null) { continue; }
                    if (self::unavailable($entry)) {
                        $notice = SelectionOutputRenderer::render($entry, ['layout' => 'smartbrowser.resource', 'purpose' => $purpose, 'showUnavailable' => $visibility]);
                        if ($notice !== '') { $html .= '<li>' . $notice . '</li>'; }
                        continue;
                    }
                    $html .= '<li>' . self::escape($item->title) . '</li>';
                    continue;
                }
                $selected = $prepared['article:' . $item->id] ?? null;
                if ($selected === null) { continue; }
                $html .= $this->resourceItem($item, $layout, $selected, $purpose, (int) ($article->id ?? 0));
            }
            if ($mode !== 'render') { $html .= '</ul>'; }
            $html .= '</div>';
            if ($mode === 'list_manual') {
                $filters = $block['filters'];
                $limitSummary = $config['display'] === 'separate' && array_key_exists('limit', $filters) ? ' · ' . self::escape(Text::_('PLG_CONTENT_SOURCES_CRITERIA_LIMIT')) . ': ' . $filters['limit'] : '';
                $html .= '<div class="sources-preview-criteria">' . self::escape(Text::_('PLG_CONTENT_SOURCES_CRITERIA_TAGS')) . ': '
                    . self::escape($this->filterTitles('tags', $filters['tags'])) . ' · ' . self::escape(Text::_('PLG_CONTENT_SOURCES_CRITERIA_CATEGORIES')) . ': '
                    . self::escape($this->filterTitles('categories', $filters['categories'])) . $limitSummary . '</div>';
            }
            if ($mode === 'render' && ($introHtml !== '' || isset($block['group']))) {
                $results = substr($html, $start); $html = substr($html, 0, $start);
                $html .= $this->itemLayout('sources.group')->render([
                    'introductions_html'=>$introHtml, 'results_html'=>$results, 'introductions'=>$block['introductions'] ?? [],
                    'group'=>$block['group'] ?? null, 'layout'=>$block['layout'], 'display'=>$config['display'],
                    'purpose'=>$purpose === 'preview' ? 'preview' : 'output', 'parent_article_id'=>(int) ($article->id ?? 0),
                    'collapsible'=>(bool) array_filter($block['introductions'] ?? [], static fn($intro)=>($intro['presentation']['layout'] ?? '') === 'collapsible'),
                ]);
            }
        }
        return $html === '' ? '' : '<section class="sources-section jl-margin-top">' . $html . '</section>';
    }

    private static function unavailable(array $entry): bool
    {
        return !empty($entry['unavailable']) || !empty($entry['resource']['unavailable']) || (int) ($entry['resource']['metadata']['state'] ?? 1) === -2;
    }

    private function introduction(array $intro, object $article, string $purpose, string $layout, string $display): string
    {
        self::$introductionDepth++;
        try {
            $presentation = $intro['presentation'] ?? IntroUsage::presentation([]);
            $selected = $this->prepareIntroduction($intro);
            if ($selected !== null && self::unavailable($selected)) { return ''; }
            // Protect Sources from category/blog token handling, then use the same renderer.
            $replacements = [];
            $prefix = 'SOURCES_INTRO_' . hash('sha256', (string) $intro['entity']->description) . '_';
            $rawDescription = in_array($presentation['elements'], ['both','description'], true) ? (string) $intro['entity']->description : '';
            $description = $rawDescription;
            if ($rawDescription !== '' && empty($intro['entity']->sources_description_plain)) {
                $description = InlineTokens::replace($rawDescription, static function (array $nested) use (&$replacements, $prefix): string {
                    $marker = $prefix . count($replacements) . '_END';
                    $replacements[$marker] = $nested;
                    return $marker;
                });
                $description = \Joomla\CMS\HTML\HTMLHelper::_('content.prepare', $description, null,
                    $intro['type'] === 'tags' ? 'com_tags.tag' : 'com_content.category');
                foreach ($replacements as $marker => $nested) {
                    if (str_contains($description, $marker)) {
                        $description = str_replace($marker, $this->render($nested, $article, 'render', $purpose), $description);
                    }
                }
            }
            return $this->itemLayout('sources.' . ($intro['type'] === 'tags' ? 'tag' : 'category') . '-intro')->render([
                'entity' => clone $intro['entity'], 'type' => $intro['type'], 'purpose' => $purpose === 'preview' ? 'preview' : 'output',
                'layout' => $layout, 'display' => $display, 'parent_article_id' => (int) ($article->id ?? 0),
                'criteria' => $intro['criteria'], 'public_only' => $this->publicOnly, 'depth' => 1,
                'description_html' => $description,
                'presentation'=>$presentation, 'selected'=>$selected,
            ]);
        } finally { self::$introductionDepth--; }
    }

    public function prepareIntroduction(array $intro): ?array
    {
        if (!ComponentHelper::isEnabled('com_smartbrowser')) { return null; }
        $this->app->bootComponent('com_smartbrowser');
        if (!class_exists(\SuperSoft\Component\Smartbrowser\Administrator\Support\ConsumerUsage::class)) { return null; }
        IntroUsage::register();
        $adapter = $intro['type']; $type = $adapter === 'tags' ? 'tag' : 'category';
        $profile = IntroUsage::profile() + ['visual.thumbnailOverride'=>true,'visual.iconOverride'=>true,'visual.presentation'=>true];
        $config = SelectionFieldSupport::configuration(['adapter'=>$adapter,'multiple'=>true,'selection_target'=>'node',
            'selection_profile'=>json_encode($profile, JSON_THROW_ON_ERROR)]);
        $config['consumer'] = 'sources';
        $prepared = SourceFieldData::withoutRendering(static fn()=>SelectionFieldSupport::prepare(json_encode(['version'=>1,'items'=>[
            ['selection'=>['adapter'=>$adapter,'id'=>$type . ':' . $intro['entity']->id], 'usage'=>(object) ($intro['usage'] ?? [])],
        ]], JSON_THROW_ON_ERROR), $config, null, true));
        return empty($prepared['invalid']) && isset($prepared['items'][0]) ? $prepared['items'][0] : ['unavailable'=>true];
    }

    public function matchingArticleIds(array $config): array
    {
        $ids = [];
        foreach ($this->resolveBlocks($config, 'matches', InlineConfig::MAX_ITEMS, false) as $block) {
            foreach ($block['items'] as $item) {
                if (empty($item->sources_unavailable)) { $ids[(int) $item->id] = (int) $item->id; }
            }
        }
        return array_values($ids);
    }

    /** Shared data-only block selection/merge/order pipeline; no layouts or SmartBrowser calls. */
    public function resolveBlocks(array $config, string $mode = 'render', ?int $budget = null, bool $includeIntroductions = true): array
    {
        $remainingBudget = $budget ?? self::$remainingItems;
        $blocks = [];
        $remaining = $config['display'] === 'merged' ? 2000 : InlineConfig::MAX_ITEMS;
        $commonOrder = $config['display'] === 'merged' && $config['ordering']['mode'] === 'global' && $mode !== 'list_manual' ? $config['ordering']['order'] : null;
        $sourceBlocks = (static function () use ($config) {
            foreach ($config['blocks'] as $blockIndex=>$source) {
                $rules = (array) ($source['filters']['rules'] ?? []);
                if ($config['display'] === 'separate' && ($rules['organization'] ?? '') === 'separate' && !empty($source['filters']['categories'])) {
                    foreach (SelectionUsage::ids($source['filters']['categories']) as $index=>$id) {
                        $copy = $source;
                        $copy['groupCategory'] = $id;
                        $copy['group'] = ['type'=>'categories', 'id'=>$id, 'index'=>$index, 'block_index'=>$blockIndex];
                        yield $copy;
                    }
                } elseif ($config['display'] === 'separate' && !empty($source['grouped']) && !isset($rules['organization']) && $source['type'] !== 'articles') {
                    foreach ($source['filters'][$source['type']] as $index=>$selection) {
                        $copy = $source; $copy['filters'][$source['type']] = [$selection];
                        $copy['group'] = ['type'=>$source['type'], 'id'=>SelectionUsage::ids([$selection])[0], 'index'=>$index, 'block_index'=>$blockIndex];
                        yield $copy;
                    }
                } else { yield $source; }
            }
        })();
        $renderedGroups = [];
        foreach ($sourceBlocks as $block) {
            if ($remaining <= 0 || $remainingBudget <= 0) { break; }
            $items = array_slice($this->resolve($block, $mode !== 'list_manual', $commonOrder, $config['display'] !== 'merged'), 0, min($remaining, $remainingBudget));
            $remaining -= count($items);
            $remainingBudget -= count($items);
            if ($budget === null) { self::$remainingItems -= count($items); }
            if ($items || $mode === 'list_manual') {
                if (isset($block['groupCategory'])) {
                    $index = $block['group']['block_index'];
                    $block['firstVisibleGroup'] = !isset($renderedGroups[$index]);
                    $renderedGroups[$index] = true;
                }
                $blocks[] = ['title' => $block['title'], 'layout' => $block['presentation']['layout'], 'items' => $items, 'filters' => $block['filters'],
                    ...(isset($block['group']) ? ['group'=>$block['group']] : []),
                    ...($includeIntroductions && self::$renderDepth <= 1 && self::$introductionDepth === 0 && !self::$embedded
                        && !empty($block['showIntro']) && in_array($mode, ['render', 'email'], true) ? ['introductions' => $this->resolveIntroductions($block)] : [])];
            }
        }
        if ($config['display'] === 'merged' && $mode !== 'list_manual') {
            $unique = [];
            $introductions = [];
            foreach ($blocks as $block) {
                foreach ($block['items'] as $item) { $unique[$item->id] ??= $item; }
                foreach ($block['introductions'] ?? [] as $intro) { $introductions[$intro['type'] . ':' . $intro['entity']->id] ??= $intro; }
            }
            $items = array_values($unique);
            if ($config['ordering']['mode'] === 'global') { $items = $this->sortItems($items, $config['ordering']['order']); }
            $limit = $config['presentation']['limit'];
            $items = array_slice($items, 0, $limit ?: InlineConfig::MAX_ITEMS);
            $blocks = $items ? [['title' => $config['presentation']['title'], 'layout' => $config['presentation']['layout'], 'items' => $items,
                ...($introductions ? ['introductions' => array_values($introductions)] : [])]] : [];
        }
        return $blocks;
    }

    /** Resolve only primary taxonomy entities, never their article lists or content events. */
    public function resolveIntroductions(array $block): array
    {
        if (empty($block['showIntro']) || !in_array($block['type'], ['categories', 'tags'], true)) { return []; }
        $type = $block['type'];
        $ids = SelectionUsage::ids($block['filters'][$type]);
        $rules = (array) ($block['filters']['rules'] ?? []);
        if (isset($block['groupCategory'])) {
            if ($type === 'categories' && ($rules['headers'] ?? 'first') === 'all') {
                $ids = [$block['groupCategory']];
            } elseif (empty($block['firstVisibleGroup'])) {
                return [];
            }
        }
        if (($rules['headers'] ?? '') === 'first') { $ids = array_slice($ids, 0, 1); }
        if (!$ids) { return []; }
        $levels = array_map('intval', ($this->publicOnly ? new User(0) : $this->app->getIdentity())->getAuthorisedViewLevels());
        $access = implode(',', $levels ?: [0]);
        $table = $this->db->quoteName('#__' . $type);
        $query = $this->db->getQuery(true)->select('t.id, t.title, t.alias, t.description, t.params, t.language' . ($type === 'tags' ? ', t.images' : ''))
            ->from($table . ' AS t')->where('t.id IN (' . implode(',', $ids) . ')')
            ->where('t.published = 1')->where('t.access IN (' . $access . ')');
        if ($type === 'categories') {
            $query->where('t.extension = ' . $this->db->quote('com_content'));
            $query->where('NOT EXISTS (SELECT 1 FROM ' . $table . ' AS ancestor WHERE ancestor.lft <= t.lft AND ancestor.rgt >= t.rgt AND ancestor.extension = '
                . $this->db->quote('com_content') . ' AND (ancestor.published != 1 OR ancestor.access NOT IN (' . $access . ')))');
        }
        if (method_exists($this->app, 'getLanguageFilter') && $this->app->getLanguageFilter()) {
            $query->where('t.language IN (' . $this->db->quote($this->app->getLanguage()->getTag()) . ',' . $this->db->quote('*') . ')');
        }
        $rows = RequestCache::remember(RequestCache::key('introductions', [spl_object_id($this->db), (string) $query]),
            fn() => $this->db->setQuery($query, 0, InlineConfig::MAX_ITEMS)->loadObjectList('id'));
        $result = [];
        foreach ($ids as $id) {
            $usage = [];
            foreach ($block['filters'][$type] as $entry) { if (SelectionUsage::ids([$entry])[0] === $id && is_array($entry)) { $usage = $entry['usage'] ?? []; break; } }
            if (isset($rows[$id])) { $result[] = ['type' => $type, 'entity' => IntroUsage::entity($rows[$id], $usage),
                'usage'=>$usage, 'presentation'=>IntroUsage::presentation($usage),
                'criteria' => ['tags' => SelectionUsage::ids($block['filters']['tags']), 'categories' => SelectionUsage::ids($block['filters']['categories'])]]; }
        }
        return $result;
    }

    private function baseQuery()
    {
        $levels = array_map('intval', ($this->publicOnly ? new User(0) : $this->app->getIdentity())->getAuthorisedViewLevels());
        $access = implode(',', $levels ?: [0]);
        $now = $this->db->quote(Factory::getDate()->toSql());
        $null = $this->db->quote($this->db->getNullDate());
        $query = $this->db->getQuery(true)->select('a.*, c.title AS cat_title, c.alias AS cat_alias, c.lft AS category_lft')
            ->from($this->db->quoteName('#__content', 'a'))
            ->join('INNER', $this->db->quoteName('#__categories', 'c') . ' ON c.id = a.catid')
            ->where('a.state = 1')->where('c.published = 1')
            ->where('a.access IN (' . $access . ')')->where('c.access IN (' . $access . ')')
            ->where('(a.publish_up IS NULL OR a.publish_up = ' . $null . ' OR a.publish_up <= ' . $now . ')')
            ->where('(a.publish_down IS NULL OR a.publish_down = ' . $null . ' OR a.publish_down >= ' . $now . ')')
            ->where('NOT EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__categories') . ' AS ancestor WHERE ancestor.lft <= c.lft AND ancestor.rgt >= c.rgt AND ancestor.extension = ' . $this->db->quote('com_content') . ' AND (ancestor.published != 1 OR ancestor.access NOT IN (' . $access . ')))');
        if (method_exists($this->app, 'getLanguageFilter') && $this->app->getLanguageFilter()) {
            $language = $this->db->quote($this->app->getLanguage()->getTag());
            $query->where('a.language IN (' . $language . ',' . $this->db->quote('*') . ')')
                ->where('c.language IN (' . $language . ',' . $this->db->quote('*') . ')');
        }
        return $query;
    }

    /** Resolve every candidate through the public read-only policy, including dynamic articles. */
    public function prepareOutput(array $items, array $context = []): array
    {
        if (!$items || !ComponentHelper::isEnabled('com_smartbrowser')) { return []; }
        $this->app->bootComponent('com_smartbrowser');
        if (!method_exists(SelectionOutputRenderer::class, 'showUnavailable')) { throw new \RuntimeException('SmartBrowser 4.1.2+ is required for Sources output.'); }
        $entries = array_map(static fn($item) => [
            'selection' => ['adapter' => 'articles', 'id' => 'article:' . (int) $item->id],
            'usage' => $item->sources_usage ?? [],
        ], $items);
        $settings = SelectionFieldSupport::configuration([
            'adapter' => 'articles', 'multiple' => true,
            'selection_profile' => '{"article.displayedName":{},"visual.thumbnailOverride":{},"visual.iconOverride":{"presentation":"secondary"},"visual.presentation":{"presentation":"secondary"}}',
        ]);
        $prepared = [];
        $denied = [];
        foreach ($items as $item) { if (!empty($item->sources_unavailable)) { $denied['article:' . $item->id] = true; } }
        $missing = []; $keys = [];
        foreach ($entries as $entry) {
            $id = $entry['selection']['id'];
            $keys[$id] = RequestCache::key('selection', [$context, $settings, $entry, isset($denied[$id])]);
            $hit = false; $cached = RequestCache::get($keys[$id], $hit);
            if ($hit) { if ($cached !== null) { $prepared[$id] = $cached; } }
            else { $missing[] = $entry; }
        }
        if (!$missing) { return $prepared; }
        $result = SourceFieldData::withoutRendering(static fn() => SelectionFieldSupport::prepare(
            json_encode(['version' => 1, 'items' => $missing], JSON_THROW_ON_ERROR), $settings, null, true));
        if (empty($result['invalid'])) {
            foreach ($missing as $entry) { RequestCache::put($keys[$entry['selection']['id']], null); }
            foreach ($result['items'] ?? [] as $entry) {
                if (array_key_exists($entry['selection']['id'] ?? '', $keys)) {
                    if (isset($denied[$entry['selection']['id']]) || self::unavailable($entry)) {
                        $entry = ['selection' => $entry['selection'], 'usage' => $entry['usage'] ?? [], 'unavailable' => true];
                    }
                    $prepared[$entry['selection']['id']] = $entry;
                    RequestCache::put($keys[$entry['selection']['id']], $entry);
                }
            }
        }
        return $prepared;
    }

    public function resolve(array $block, bool $includeAuto = true, ?string $orderOverride = null, bool $applyLimit = true): array
    {
        $items = [];
        if ($block['type'] === 'articles' && $block['articles']) {
            $ids = SelectionUsage::ids($block['articles']);
            $query = $this->baseQuery()->where('a.id IN (' . implode(',', $ids) . ')');
            $manual = RequestCache::remember(RequestCache::key('articles', [spl_object_id($this->db), (string) $query, 'id', $this->queryLimit]),
                fn() => $this->db->setQuery($query, 0, $this->queryLimit)->loadObjectList('id'));
            foreach ($ids as $id) {
                $items[$id] = $manual[$id] ?? (object) ['id' => $id, 'title' => '', 'introtext' => '', 'fulltext' => '', 'images' => '{}', 'sources_unavailable' => true];
            }
            $items = $this->applyUsage($items, $block['articles']);
        }
        $tags = SelectionUsage::ids($block['filters']['tags']);
        $categories = SelectionUsage::ids($block['filters']['categories']);
        $rules = (array) ($block['filters']['rules'] ?? []);
        $enabled = $block['type'] === 'categories' ? (bool) $categories : ($block['type'] === 'tags' && (bool) $tags);
        if ($includeAuto && $enabled) {
            $query = $this->baseQuery();
            // AND semantics without GROUP BY on full article rows (portable with ONLY_FULL_GROUP_BY).
            $strictTags = $this->publicOnly || $this->params->get('strict_taxonomy_access', false);
            $tagReader = $this->publicOnly ? new User(0) : $this->app->getIdentity();
            $tagLanguage = $strictTags && method_exists($this->app, 'getLanguageFilter') && $this->app->getLanguageFilter()
                ? ' AND t.language IN (' . $this->db->quote('*') . ',' . $this->db->quote($this->app->getLanguage()->getTag()) . ')' : '';
            if ($tags && !$rules) { $query->where('a.id IN (SELECT m.content_item_id FROM ' . $this->db->quoteName('#__contentitem_tag_map')
                . ' AS m ' . ($strictTags ? ' INNER JOIN ' . $this->db->quoteName('#__tags') . ' AS t ON t.id = m.tag_id AND t.published = 1 AND t.access IN (' . implode(',', array_map('intval', $tagReader->getAuthorisedViewLevels()) ?: [0]) . ')' . $tagLanguage . ' ' : '')
                . ' WHERE m.type_alias = ' . $this->db->quote('com_content.article') . ' AND m.tag_id IN (' . implode(',', $tags)
                . ') GROUP BY m.content_item_id HAVING COUNT(DISTINCT m.tag_id) = ' . count($tags) . ')'); }
            if ($rules) {
                $access = implode(',', array_map('intval', $tagReader->getAuthorisedViewLevels()) ?: [0]);
                $language = method_exists($this->app, 'getLanguageFilter') && $this->app->getLanguageFilter()
                    ? ' AND %s.language IN (' . $this->db->quote('*') . ',' . $this->db->quote($this->app->getLanguage()->getTag()) . ')' : '';
                $this->matchTags($query, $tags, $rules['tagMatch'] ?? 'all', !empty($rules['tagDescendants']), $access, $language);
                $this->matchTags($query, SelectionUsage::ids($rules['extraTags'] ?? []), $rules['extraMatch'] ?? 'all', !empty($rules['extraDescendants']), $access, $language);
            }
            $categoryOwner = 'a.catid';
            if ($categories && !empty($rules['categoryDescendants'])) {
                $categoryOwner = $this->categoryOwner($categories, ($rules['hierarchy'] ?? 'specific') === 'general');
            }
            if (isset($block['groupCategory'])) {
                $query->where($categoryOwner . ' = ' . (int) $block['groupCategory']);
            } elseif ($categories) {
                $query->where($categoryOwner . ' IN (' . implode(',', $categories) . ')');
            }
            if ($categories && $orderOverride === null && (($rules['organization'] ?? '') === 'ordered'
                || (!isset($rules['organization']) && $block['type'] === 'categories' && $block['filters']['order'] === 'ordering-asc'))) {
                $cases = []; foreach ($categories as $index => $id) { $cases[] = 'WHEN ' . $id . ' THEN ' . $index; }
                $query->order('CASE ' . $categoryOwner . ' ' . implode(' ', $cases) . ' ELSE ' . count($categories) . ' END ASC');
            }
            $query->order(self::sqlOrder($orderOverride ?? $block['filters']['order']));
            $automatic = RequestCache::remember(RequestCache::key('articles', [spl_object_id($this->db), (string) $query, null, $this->queryLimit]),
                fn() => $this->db->setQuery($query, 0, $this->queryLimit)->loadObjectList());
            foreach ($automatic as $item) { $items[$item->id] ??= $item; }
        }
        $items = array_values($items);
        if ($orderOverride !== null) { $items = $this->sortItems($items, $orderOverride); }
        return array_slice($items, 0, !$applyLimit || $block['type'] === 'articles' ? InlineConfig::MAX_ITEMS : ($block['filters']['limit'] ?: InlineConfig::MAX_ITEMS));
    }

    private function matchTags($query, array $ids, string $match, bool $descendants, string $access, string $language): void
    {
        if (!$ids) { return; }
        $table = $this->db->quoteName('#__tags');
        $eligible = static fn(string $alias) => "$alias.published = 1 AND $alias.access IN ($access)"
            . ($language !== '' ? sprintf($language, $alias) : '');
        $from = ' FROM ' . $this->db->quoteName('#__contentitem_tag_map') . ' AS m INNER JOIN ' . $table . ' AS t ON t.id = m.tag_id';
        $where = ' WHERE m.content_item_id = a.id AND m.type_alias = ' . $this->db->quote('com_content.article') . ' AND ' . $eligible('t');
        $root = $descendants ? 'r.id' : 't.id';
        if ($descendants) {
            $from .= ' INNER JOIN ' . $table . ' AS r ON r.lft <= t.lft AND r.rgt >= t.rgt';
            $where .= ' AND ' . $eligible('r')
                . ' AND NOT EXISTS (SELECT 1 FROM ' . $table . ' AS ancestor WHERE ancestor.parent_id > 0 AND ancestor.lft <= t.lft AND ancestor.rgt >= t.rgt AND NOT (' . $eligible('ancestor') . '))';
        }
        $query->where('EXISTS (SELECT 1' . $from . $where . ' AND ' . $root . ' IN (' . implode(',', $ids) . ')'
            . ($match === 'all' && count($ids) > 1 ? ' GROUP BY m.content_item_id HAVING COUNT(DISTINCT ' . $root . ') = ' . count($ids) : '') . ')');
    }

    private function categoryOwner(array $categories, bool $general): string
    {
        $query = $this->db->getQuery(true)->select('r.id')->from($this->db->quoteName('#__categories', 'r'))
            ->where('r.id IN (' . implode(',', $categories) . ')')->where('r.lft <= c.lft')->where('r.rgt >= c.rgt')
            ->where('r.extension = ' . $this->db->quote('com_content'))
            ->order('r.lft ' . ($general ? 'ASC' : 'DESC'))->setLimit(1);
        return '(' . $query . ')';
    }

    private function applyUsage(array $items, array $entries): array
    {
        foreach ($entries as $entry) {
            if (!is_array($entry)) { continue; }
            $id = (int) substr($entry['selection']['id'], 8);
            if (!isset($items[$id])) { continue; }
            $item = clone $items[$id];
            $item->sources_usage = $entry['usage'];
            $name = $entry['usage']['article.displayedName'] ?? '';
            if (empty($item->sources_unavailable) && is_string($name) && trim($name) !== '') { $item->title = trim($name); }
            $items[$id] = $item;
        }
        return $items;
    }

    private static function sqlOrder(string $order): string
    {
        return match ($order) {
            'published-desc' => 'a.publish_up DESC, a.created DESC, a.id DESC',
            'published-asc' => 'a.publish_up ASC, a.created ASC, a.id ASC',
            'created-desc' => 'a.created DESC, a.id DESC', 'created-asc' => 'a.created ASC, a.id ASC',
            'title-asc' => 'a.title ASC, a.id ASC', 'title-desc' => 'a.title DESC, a.id DESC',
            'ordering-asc' => 'c.lft ASC, a.ordering ASC, a.id ASC',
            default => throw new \InvalidArgumentException('Invalid Sources ordering.'),
        };
    }

    private function sortItems(array $items, string $order): array
    {
        if (!in_array($order, InlineConfig::ORDERS, true)) { throw new \InvalidArgumentException('Invalid Sources ordering.'); }
        [$field, $direction] = explode('-', $order);
        $keys = match ($field) { 'published' => ['publish_up', 'created', 'id'], 'created' => ['created', 'id'], 'title' => ['title', 'id'], 'ordering' => ['category_lft', 'ordering', 'id'] };
        usort($items, static function ($left, $right) use ($keys, $direction) {
            foreach ($keys as $key) {
                $a = $left->$key ?? ''; $b = $right->$key ?? '';
                $difference = $key === 'title' ? strcmp(StringHelper::strtolower((string) $a), StringHelper::strtolower((string) $b)) : ($a <=> $b);
                if ($difference) { return $direction === 'desc' ? -$difference : $difference; }
            }
            return 0;
        });
        return $items;
    }

    private function resourceItem(object $item, string $layout, array $selected, string $purpose, int $parentArticleId = 0): string
    {
        $visibility = $this->params->get('show_unavailable', '');
        $unavailable = self::unavailable($selected);
        $presentation = null;
        if ($unavailable) {
            if (!SelectionOutputRenderer::showUnavailable($visibility)) { return ''; }
            $presentation = SelectionOutputRenderer::displayData(['unavailable' => true]);
            $selected = $presentation['selected'];
            $item = (object) ['id' => 0, 'title' => $presentation['title'], 'introtext' => '', 'fulltext' => '', 'images' => '{}'];
        }
        $cycle = !$unavailable && (isset(self::$embedded[$item->id]) || (int) $item->id === $parentArticleId);
        $depth = count(self::$embedded) + 1;
        $reason = !$unavailable && $layout === 'contents' ? ($cycle ? 'cycle' : ($depth > max(1, (int) $this->params->get('contents_levels', 3)) ? 'depth' : null)) : null;
        $headerOnly = $reason !== null;
        $renderKey = $item->id . ':' . (int) $headerOnly;
        if (isset(self::$renderingItems[$renderKey])) { return ''; }
        $renderer = $this->itemLayout('sources.item');
        $wasActive = isset(self::$embedded[$item->id]);
        self::$renderingItems[$renderKey] = true;
        if (!$wasActive && $layout === 'contents' && !$headerOnly) { self::$embedded[$item->id] = true; }
        $level = ob_get_level();
        try {
            $renderItem = clone $item;
            if ($headerOnly) {
                // Old overrides must not expand the detached body or prepared Sources fields.
                $renderItem->introtext = $renderItem->fulltext = $renderItem->text = '';
            }
            $render = fn(?callable $nestedPreview = null, ?object $previewItem = null) => $renderer->render([
                'item' => clone ($previewItem ?? $renderItem), 'layout' => $layout, 'selected' => $selected,
                'purpose' => $purpose === 'preview' ? 'preview' : 'output', 'parent_article_id' => $parentArticleId,
                'showUnavailable' => $visibility,
                'unavailable' => $unavailable, 'unavailable_presentation' => $presentation,
                'header_only' => $headerOnly, 'fallback_reason' => $reason, 'depth' => $depth,
                'read_more_text' => $headerOnly ? Text::_('PLG_CONTENT_SOURCES_EMAIL_READ_MORE') : '',
                ...($nestedPreview === null ? [] : ['render_nested_sources_preview' => $nestedPreview]),
            ]);
            if ($unavailable) { return SourceFieldData::withoutRendering($render); }
            if ($headerOnly) { return SourceFieldData::withoutRendering($render); }
            if ($layout === 'contents' && $purpose === 'preview') { return $this->previewContents($item, $render); }
            return $layout === 'contents' ? SourceFieldData::withRendering($render) : SourceFieldData::withoutRendering($render);
        } finally {
            unset(self::$renderingItems[$renderKey]);
            if (!$wasActive) { unset(self::$embedded[$item->id]); }
            while (ob_get_level() > $level) { ob_end_clean(); }
        }
    }

    private function itemLayout(string $name): FileLayout
    {
        $renderer = new FileLayout($name, null, ['component' => 'com_content', 'client' => 0]);
        $paths = $renderer->getDefaultIncludePaths();
        if (!$this->app->isClient('site')) {
            $query = $this->db->getQuery(true)->select('template')->from('#__template_styles')
                ->where('client_id = 0')->where('home != ' . $this->db->quote('0'))->order('id ASC');
            $template = basename((string) $this->db->setQuery($query, 0, 1)->loadResult());
            if ($template !== '') {
                array_unshift($paths, JPATH_SITE . '/templates/' . $template . '/html/layouts/com_content', JPATH_SITE . '/templates/' . $template . '/html/layouts');
            }
        }
        $renderer->setIncludePaths([...$paths, dirname(__DIR__, 2) . '/layouts']);
        return $renderer;
    }

    private function previewContents(object $item, callable $render): string
    {
        $containers = [];
        $previewItem = clone $item;
        foreach (['introtext', 'fulltext'] as $part) {
            // Replace only the detached preview copy, before the template splits/prepares its body.
            $previewItem->$part = InlineTokens::replace((string) ($item->$part ?? ''),
                fn(array $config): string => $this->nestedPreview($config, $item));
        }
        if (ComponentHelper::isEnabled('com_fields') && class_exists(FieldsHelper::class)) {
            // Read field data with Joomla's normal ACL/category/language filtering, never field HTML.
            $fields = RequestCache::remember(RequestCache::key('preview-fields', [
                $item->id ?? 0, $item->catid ?? 0, $item->fieldscatid ?? null,
                $item->assigned_cat_ids ?? null, $item->language ?? '',
            ]), static fn() => FieldsHelper::getFields('com_content.article', clone $item, false));
            foreach ($fields as $field) {
                $config = SourceFieldData::configuration($field);
                if ($config !== null && $config['blocks']) { $containers[] = $config; }
            }
        }
        $nestedHtml = '';
        foreach ($containers as $config) {
            $nestedHtml .= $this->nestedPreview($config, $item);
        }
        $consumed = false;
        $slot = static function () use (&$consumed, $nestedHtml): string {
            if ($consumed) { return ''; }
            $consumed = true; return $nestedHtml;
        };
        self::$contentsPreviewDepth++;
        try { $html = SourceFieldData::withoutRendering(static fn() => $render($slot, $previewItem)); }
        finally { self::$contentsPreviewDepth--; }
        // Older overrides keep their previews until they adopt the in-article slot.
        return $consumed ? $html : $html . $nestedHtml;
    }

    private function nestedPreview(array $config, object $item): string
    {
        $token = '{sources:' . json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . '}';
        return '<div class="sources-preview-container" data-sources-preview-token="' . self::escape($token) . '">'
            . $this->render($config, $item, 'list_manual', 'preview') . '</div>';
    }


    private function filterTitles(string $type, array $ids): string
    {
        $ids = SelectionUsage::ids($ids);
        if (!$ids) { return '-'; }
        $levels = array_map('intval', $this->app->getIdentity()->getAuthorisedViewLevels());
        $query = $this->db->getQuery(true)->select('id, title')->from($this->db->quoteName($type === 'tags' ? '#__tags' : '#__categories'))
            ->where('id IN (' . implode(',', $ids) . ')')->where('published = 1')->where('access IN (' . implode(',', $levels ?: [0]) . ')');
        if ($this->publicOnly && method_exists($this->app, 'getLanguageFilter') && $this->app->getLanguageFilter()) {
            $query->where('language IN (' . $this->db->quote('*') . ',' . $this->db->quote($this->app->getLanguage()->getTag()) . ')');
        }
        $titles = $this->db->setQuery($query, 0, InlineConfig::MAX_ITEMS)->loadObjectList('id');
        return implode(', ', array_map(static fn($id) => isset($titles[$id]) ? $titles[$id]->title : '#' . $id, $ids));
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
