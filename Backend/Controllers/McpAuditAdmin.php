<?php

namespace Okay\Modules\Sviat\McpServer\Backend\Controllers;

use Okay\Admin\Controllers\IndexAdmin;
use Okay\Modules\Sviat\McpServer\Backend\AdminDate;
use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpTokensHelper;
use Okay\Modules\Sviat\McpServer\Mcp\AuditEntry;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolRegistry;

class McpAuditAdmin extends IndexAdmin
{
    public const int PAGE_SIZE = 50;
    public const int MAX_PAGE = 100000;
    public const int READS_PREVIEW = 10;
    public const string VIEW_READS = 'reads';
    public const array STATUSES = [
        AuditEntry::STATUS_OK,
        AuditEntry::STATUS_ERROR,
        AuditEntry::STATUS_DENIED,
        AuditEntry::STATUS_DRY_RUN,
    ];
    public const array ENTITY_TYPES = ['product', 'category', 'brand', 'feature', 'feature_value', 'post', 'blog_category'];
    private const string TEMPLATE = 'audit.tpl';
    private const string READS_TEMPLATE = 'audit_reads.tpl';

    /** @var array<int, string> */
    private array $tokenNames = [];
    /** @var list<string> */
    private array $toolNames = [];

    public function fetch(McpAuditHelper $auditHelper, McpTokensHelper $tokensHelper, ToolRegistry $toolRegistry): void
    {
        $filter = $this->readFilter();
        $this->toolNames = $toolRegistry->names();
        $tokenOptions = [];
        foreach ($tokensHelper->listAll() as $token) {
            $this->tokenNames[(int) $token->id] = (string) $token->name;
            if (!isset($filter['manager_id']) || (int) $token->manager_id === $filter['manager_id']) {
                $tokenOptions[] = ['id' => (int) $token->id, 'name' => (string) $token->name, 'revoked' => !empty($token->revoked_at)];
            }
        }
        $readsFilter = array_intersect_key($filter, ['token_id' => 1, 'manager_id' => 1, 'tool' => 1]);
        $this->design->assign('filter', ['token_id' => $filter['token_id'] ?? '', 'tool' => $filter['tool'] ?? '', 'status' => $filter['status'] ?? '']);
        $this->design->assign('statuses', self::STATUSES);
        $this->design->assign('token_options', $tokenOptions);
        $this->design->assign('tool_names', $this->toolNames);

        if ($this->request->get('view') === self::VIEW_READS) {
            $reads = $this->paged(fn(int $page, int $limit) => $auditHelper->findReads($readsFilter, $page, $limit));
            $this->design->assign('reads', array_map($this->presentRead(...), $reads['items']));
            $this->response->setContent($this->design->fetch(self::READS_TEMPLATE));
            return;
        }

        $result = $this->paged(fn(int $page, int $limit) => $auditHelper->find($filter, $page, $limit));
        $this->design->assign('items', array_map($this->present(...), $result['items']));

        // Лічильники читань не мають статусу, тож фільтр за результатом їх ховає.
        $reads = isset($filter['status']) ? ['items' => [], 'total' => 0] : $auditHelper->findReads($readsFilter, 1, self::READS_PREVIEW);
        $this->design->assign('reads', array_map($this->presentRead(...), $reads['items']));
        $this->design->assign('reads_total', $reads['total']);
        $this->design->assign('reads_more', $reads['total'] > count($reads['items']));
        $this->response->setContent($this->design->fetch(self::TEMPLATE));
    }

    /**
     * Сторінка за пагінацією ядра. «Показати все» виконується, лише поки все вміщується в одну
     * вибірку хелпера (McpAuditHelper::MAX_LIMIT); довший журнал лишається посторінковим.
     *
     * @param \Closure(int, int): array{items: list<object>, total: int} $find
     * @return array{items: list<object>, total: int}
     */
    private function paged(\Closure $find): array
    {
        $page = min(self::MAX_PAGE, max(1, (int) $this->request->get('page', 'integer')));
        $result = $find($page, self::PAGE_SIZE);
        $pagesCount = (int) ceil($result['total'] / self::PAGE_SIZE);

        if ($this->request->get('page') === 'all' && $result['total'] <= McpAuditHelper::MAX_LIMIT) {
            if ($result['total'] > self::PAGE_SIZE) {
                $result = $find(1, McpAuditHelper::MAX_LIMIT);
            }
            $pagesCount = min(1, $pagesCount);
        } elseif ($pagesCount > 0 && $page > $pagesCount) {
            $page = $pagesCount;
            $result = $find($page, self::PAGE_SIZE);
        }

        $this->design->assign('total', $result['total']);
        $this->design->assign('pages_count', $pagesCount);
        $this->design->assign('current_page', $page);
        $this->design->assign('show_all', $result['total'] <= McpAuditHelper::MAX_LIMIT);

        return $result;
    }

    /** @return array{token_id?: int, manager_id?: int, tool?: string, status?: string} */
    private function readFilter(): array
    {
        $filter = [];

        // Без права managers видно лише власну активність; фільтр за токеном її не розширює.
        if (!$this->managers->access('managers', $this->manager)) {
            $filter['manager_id'] = (int) $this->manager->id;
        }

        $tokenId = (int) $this->request->get('token_id', 'integer');
        if ($tokenId > 0) {
            $filter['token_id'] = $tokenId;
        }

        $tool = $this->request->get('tool');
        if (is_string($tool) && preg_match('/^[a-z0-9_]{1,64}$/', $tool) === 1) {
            $filter['tool'] = $tool;
        }

        $status = $this->request->get('status');
        if (is_string($status) && in_array($status, self::STATUSES, true)) {
            $filter['status'] = $status;
        }

        return $filter;
    }

    private function presentRead(object $row): object
    {
        $day = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) ($row->day ?? ''));
        $first = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) ($row->first_at ?? ''));
        $last = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) ($row->last_at ?? ''));

        return (object) [
            'day' => $day === false ? '' : $day->format('d.m.Y'),
            'token_id' => (int) ($row->token_id ?? 0),
            'token_name' => $this->tokenNames[(int) ($row->token_id ?? 0)] ?? '',
            'tool' => (string) ($row->tool ?? ''),
            'tool_known' => in_array($row->tool ?? null, $this->toolNames, true),
            'hits' => (int) ($row->hits ?? 0),
            'period' => $first === false || $last === false ? '' : $first->format('H:i') . '–' . $last->format('H:i'),
        ];
    }

    private function present(object $row): object
    {
        $row->created_at = AdminDate::display($row->created_at ?? null);
        $row->token_name = $this->tokenNames[(int) ($row->token_id ?? 0)] ?? '';
        $row->tool_known = in_array($row->tool ?? null, $this->toolNames, true);
        $row->entity_known = in_array($row->entity_type ?? null, self::ENTITY_TYPES, true);
        $row->changes_pretty = '';
        if (is_string($row->changes ?? null) && $row->changes !== '') {
            $decoded = json_decode($row->changes);
            if ($decoded instanceof \stdClass && ($decoded->_truncated ?? false) === true && is_string($decoded->head ?? null)) {
                $row->changes_pretty = $decoded->head . "\n" . McpAuditHelper::TRUNCATION_MARKER;
            } else {
                $pretty = $decoded === null ? false : json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $row->changes_pretty = $pretty === false ? $row->changes : $pretty;
            }
        }

        return $row;
    }
}
