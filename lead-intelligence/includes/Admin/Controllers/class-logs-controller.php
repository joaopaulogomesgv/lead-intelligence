<?php
namespace LeadIntelligence\Admin\Controllers;

use LeadIntelligence\Database\DbSchema;
use LeadIntelligence\Logger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Controller de Visualização e Gestão de Logs do Sistema
 */
class LogsController {

    public static function render() {
        global $wpdb;

        // Limpeza manual de logs
        if (isset($_POST['li_clear_logs'])) {
            if (check_admin_referer('li_clear_logs_verify', 'li_nonce') && current_user_can('manage_options')) {
                $logs_table = DbSchema::get_logs_table();
                $wpdb->query("TRUNCATE TABLE {$logs_table}");
                Logger::info('Sistema', 'Logs do sistema foram limpos pelo administrador.');
                echo '<div class="notice notice-success is-dismissible"><p>Logs limpos com sucesso!</p></div>';
            }
        }

        $logs_table = DbSchema::get_logs_table();
        $categoria  = isset($_GET['cat']) ? sanitize_text_field(wp_unslash($_GET['cat'])) : '';
        $nivel      = isset($_GET['lvl']) ? sanitize_text_field(wp_unslash($_GET['lvl'])) : '';
        $search     = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $lead_id    = isset($_GET['lead_id']) ? max(0, (int) $_GET['lead_id']) : 0;
        $date_from  = isset($_GET['from']) ? sanitize_text_field(wp_unslash($_GET['from'])) : '';
        $date_to    = isset($_GET['to']) ? sanitize_text_field(wp_unslash($_GET['to'])) : '';
        $periodo    = isset($_GET['periodo']) ? sanitize_text_field(wp_unslash($_GET['periodo'])) : '';
        $page       = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;
        $per_page   = 50;
        $offset     = ($page - 1) * $per_page;

        if (!empty($date_from) || !empty($date_to)) {
            $periodo = 'custom';
        }

        $date_start = '';
        $date_end   = '';
        switch ($periodo) {
            case 'today':
                $date_start = wp_date('Y-m-d 00:00:00');
                $date_end   = wp_date('Y-m-d 23:59:59');
                break;
            case 'yesterday':
                $date_start = wp_date('Y-m-d 00:00:00', strtotime('-1 day'));
                $date_end   = wp_date('Y-m-d 23:59:59', strtotime('-1 day'));
                break;
            case '7d':
                $date_start = wp_date('Y-m-d 00:00:00', strtotime('-7 days'));
                $date_end   = wp_date('Y-m-d 23:59:59');
                break;
            case '30d':
                $date_start = wp_date('Y-m-d 00:00:00', strtotime('-30 days'));
                $date_end   = wp_date('Y-m-d 23:59:59');
                break;
            case 'custom':
                if (!empty($date_from) && !empty($date_to)) {
                    $date_start = $date_from . ' 00:00:00';
                    $date_end   = $date_to . ' 23:59:59';
                } elseif (!empty($date_from)) {
                    $date_start = $date_from . ' 00:00:00';
                    $date_end   = $date_from . ' 23:59:59';
                } elseif (!empty($date_to)) {
                    $date_end   = $date_to . ' 23:59:59';
                }
                break;
            default:
                $periodo = '';
                break;
        }

        $where = ['1=1'];
        $params = [];

        if (!empty($date_start)) {
            $where[] = "created_at >= %s";
            $params[] = $date_start;
        }
        if (!empty($date_end)) {
            $where[] = "created_at <= %s";
            $params[] = $date_end;
        }

        if (!empty($lead_id)) {
            $lid = (int) $lead_id;
            $where[] = "(
                mensagem LIKE %s OR 
                mensagem LIKE %s OR 
                contexto LIKE %s OR 
                contexto LIKE %s OR
                id = %d
            )";
            $params[] = '%#' . $lid . '%';
            $params[] = '%Lead ' . $lid . '%';
            $params[] = '%"lead_id":' . $lid . '%';
            $params[] = '%"lead_id":"' . $lid . '"%';
            $params[] = $lid;
        } elseif (!empty($search)) {
            $clean_s = trim($search);
            $numeric_id = preg_replace('/\D/', '', $clean_s);
            if (!empty($numeric_id) && strlen($numeric_id) >= 2 && (is_numeric($clean_s) || strpos($clean_s, '#') === 0)) {
                $lid = (int) $numeric_id;
                $where[] = "(
                    mensagem LIKE %s OR 
                    mensagem LIKE %s OR 
                    contexto LIKE %s OR 
                    contexto LIKE %s OR 
                    contexto LIKE %s OR
                    id = %d
                )";
                $params[] = '%#' . $lid . '%';
                $params[] = '%' . $lid . '%';
                $params[] = '%"lead_id":' . $lid . '%';
                $params[] = '%"lead_id":"' . $lid . '"%';
                $params[] = '%' . $wpdb->esc_like($clean_s) . '%';
                $params[] = $lid;
            } else {
                $like = '%' . $wpdb->esc_like($clean_s) . '%';
                $where[] = "(mensagem LIKE %s OR contexto LIKE %s)";
                $params[] = $like;
                $params[] = $like;
            }
        }

        if (!empty($categoria)) {
            $where[] = "categoria = %s";
            $params[] = $categoria;
        }

        if (!empty($nivel)) {
            $where[] = "nivel = %s";
            $params[] = $nivel;
        }

        $where_sql = implode(' AND ', $where);

        $count_sql = "SELECT COUNT(*) FROM {$logs_table} WHERE {$where_sql}";
        if (!empty($params)) {
            $count_sql = $wpdb->prepare($count_sql, $params);
        }
        $total = (int) $wpdb->get_var($count_sql);
        $total_pages = ceil($total / $per_page);

        // Resumo de níveis no filtro atual (sem filtrar por nível específico para mostrar contagem de erros/avisos/info)
        $summary_where = ['1=1'];
        $summary_params = [];
        if (!empty($date_start)) {
            $summary_where[] = "created_at >= %s";
            $summary_params[] = $date_start;
        }
        if (!empty($date_end)) {
            $summary_where[] = "created_at <= %s";
            $summary_params[] = $date_end;
        }
        if (!empty($categoria)) {
            $summary_where[] = "categoria = %s";
            $summary_params[] = $categoria;
        }
        $summary_sql = "SELECT nivel, COUNT(*) AS qty FROM {$logs_table} WHERE " . implode(' AND ', $summary_where) . " GROUP BY nivel";
        $summary_rows = !empty($summary_params)
            ? $wpdb->get_results($wpdb->prepare($summary_sql, $summary_params))
            : $wpdb->get_results($summary_sql);
        $level_counts = ['error' => 0, 'warning' => 0, 'info' => 0, 'debug' => 0];
        if (is_array($summary_rows)) {
            foreach ($summary_rows as $sr) {
                $k = strtolower((string) $sr->nivel);
                if (isset($level_counts[$k])) {
                    $level_counts[$k] = (int) $sr->qty;
                }
            }
        }

        $query = "SELECT * FROM {$logs_table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d";
        $query_params = array_merge($params, [$per_page, $offset]);
        $logs = $wpdb->get_results($wpdb->prepare($query, $query_params));

        // Prepara texto pronto para cópia dos logs filtrados (até 150 mais recentes do filtro atual)
        $export_query = "SELECT id, created_at, nivel, categoria, mensagem, contexto FROM {$logs_table} WHERE {$where_sql} ORDER BY id DESC LIMIT 150";
        $export_logs = !empty($params)
            ? $wpdb->get_results($wpdb->prepare($export_query, $params))
            : $wpdb->get_results($export_query);
        $export_lines = [];
        $periodo_labels = [
            ''          => 'Todos os períodos',
            'today'     => 'Hoje (' . wp_date('d/m/Y') . ')',
            'yesterday' => 'Ontem (' . wp_date('d/m/Y', strtotime('-1 day')) . ')',
            '7d'        => 'Últimos 7 dias',
            '30d'       => 'Últimos 30 dias',
            'custom'    => 'Personalizado (' . ($date_from ?: '...') . ' até ' . ($date_to ?: '...') . ')',
        ];
        $export_lines[] = '=== LEAD INTELLIGENCE - LOGS FILTRADOS ===';
        $export_lines[] = 'Período: ' . ($periodo_labels[$periodo] ?? 'Todos') . ' | Categoria: ' . ($categoria ?: 'Todas') . ' | Nível: ' . ($nivel ? strtoupper($nivel) : 'Todos');
        $export_lines[] = 'Total no filtro: ' . $total . ' (exibindo até 150 mais recentes) | Erros: ' . $level_counts['error'] . ' | Avisos: ' . $level_counts['warning'] . ' | Info: ' . $level_counts['info'];
        $export_lines[] = '-------------------------------------------';
        if (is_array($export_logs) && !empty($export_logs)) {
            foreach ($export_logs as $el) {
                $line = '[' . $el->created_at . '] [' . strtoupper($el->nivel) . '] [' . $el->categoria . '] ' . $el->mensagem;
                if (!empty($el->contexto)) {
                    $ctx_clean = preg_replace('/\s+/', ' ', (string) $el->contexto);
                    if (strlen($ctx_clean) > 300) {
                        $ctx_clean = substr($ctx_clean, 0, 300) . '...';
                    }
                    $line .= ' | Ctx: ' . $ctx_clean;
                }
                $export_lines[] = $line;
            }
        } else {
            $export_lines[] = 'Nenhum log encontrado para os filtros aplicados.';
        }
        $export_text = implode("\n", $export_lines);

        $categories = $wpdb->get_col("SELECT DISTINCT categoria FROM {$logs_table} ORDER BY categoria ASC");
        $input_from = !empty($date_from) ? $date_from : (!empty($date_start) ? substr($date_start, 0, 10) : '');
        $input_to   = !empty($date_to) ? $date_to : (!empty($date_end) ? substr($date_end, 0, 10) : '');
        ?>
        <div class="wrap li-wrap">
            <div class="li-header" style="display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <h2>Lead Intelligence &bull; Logs de Auditoria</h2>
                    <p class="li-subtitle">Registro de eventos do Elementor, sincronizações, webhooks e erros.</p>
                </div>
                <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                    <textarea id="li-filtered-logs-export" style="display:none;"><?php echo esc_textarea($export_text); ?></textarea>
                    <button type="button" class="button button-primary button-large" onclick="liCopyFilteredLogs(this)" style="display: inline-flex; align-items: center; gap: 6px; background: #059669; border-color: #047857; color: #fff; font-weight: 600; padding: 0 14px; height: 36px; line-height: 34px;" title="Copia até 150 logs do filtro atual (período, categoria e nível) para colar no chat">
                        <span class="dashicons dashicons-media-text" style="font-size: 17px; width: 17px; height: 17px; line-height: 17px;"></span>
                        📄 Copiar Logs Filtrados (<?php echo number_format_i18n(min($total, 150)); ?>)
                    </button>
                    <button type="button" class="button button-primary button-large" onclick="liCopyDiagnostic(this)" style="display: inline-flex; align-items: center; gap: 6px; background: #4f46e5; border-color: #4338ca; color: #fff; font-weight: 600; padding: 0 14px; height: 36px; line-height: 34px;">
                        <span class="dashicons dashicons-clipboard" style="font-size: 17px; width: 17px; height: 17px; line-height: 17px;"></span>
                        📋 Copiar Diagnóstico Completo (para IA / Chat)
                    </button>
                    <form method="post" action="" onsubmit="return confirm('Deseja realmente limpar todos os logs?');" style="margin: 0;">
                        <?php wp_nonce_field('li_clear_logs_verify', 'li_nonce'); ?>
                        <button type="submit" name="li_clear_logs" class="button button-secondary" style="height: 36px; line-height: 34px;">Limpar Todos os Logs</button>
                    </form>
                </div>
            </div>

            <!-- FILTRO DE LOGS -->
            <div class="li-card li-filter-bar">
                <form method="get" action="">
                    <input type="hidden" name="page" value="lead-intelligence-logs">
                    <?php if (!empty($periodo) && $periodo !== 'custom'): ?>
                        <input type="hidden" name="periodo" value="<?php echo esc_attr($periodo); ?>">
                    <?php endif; ?>

                    <!-- Atalhos de Período -->
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 12px; padding-bottom: 12px; border-bottom: 1px solid #e2e8f0;">
                        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                            <span style="font-size: 11px; font-weight: 700; text-transform: uppercase; color: #64748b;">Período:</span>
                            <div style="display: inline-flex; background: #f1f5f9; padding: 3px; border-radius: 6px; border: 1px solid #cbd5e1; flex-wrap: wrap;">
                                <?php
                                $log_periods = [
                                    ''          => 'Todos',
                                    'today'     => 'Hoje',
                                    'yesterday' => 'Ontem',
                                    '7d'        => '7 Dias',
                                    '30d'       => '30 Dias',
                                    'custom'    => 'Personalizado',
                                ];
                                foreach ($log_periods as $pk => $plabel):
                                    $p_args = ['page' => 'lead-intelligence-logs', 'cat' => $categoria, 'lvl' => $nivel, 's' => $search];
                                    if ($pk !== '') {
                                        $p_args['periodo'] = $pk;
                                    }
                                    $p_url = add_query_arg($p_args, admin_url('admin.php'));
                                ?>
                                    <a href="<?php echo esc_url($p_url); ?>"
                                       style="padding: 4px 10px; font-size: 12px; font-weight: 600; text-decoration: none; border-radius: 4px; <?php echo $periodo === $pk ? 'background: #0073aa; color: #fff;' : 'color: #334155;'; ?>">
                                        <?php echo esc_html($plabel); ?>
                                    </a>
                                <?php endforeach; ?>
                            </div>

                            <?php if ($periodo === 'custom'): ?>
                                <div style="display: inline-flex; align-items: center; gap: 6px; margin-left: 6px;">
                                    <input type="hidden" name="periodo" value="custom">
                                    <input type="date" name="from" value="<?php echo esc_attr($input_from); ?>" style="height: 30px; font-size: 12px;">
                                    <span style="color: #64748b; font-size: 12px;">até</span>
                                    <input type="date" name="to" value="<?php echo esc_attr($input_to); ?>" style="height: 30px; font-size: 12px;">
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Badges rápidos de Nível no período -->
                        <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                            <?php
                            $lvl_base = ['page' => 'lead-intelligence-logs', 'cat' => $categoria, 's' => $search];
                            if ($periodo !== '') $lvl_base['periodo'] = $periodo;
                            if ($periodo === 'custom') {
                                $lvl_base['from'] = $input_from;
                                $lvl_base['to']   = $input_to;
                            }
                            ?>
                            <a href="<?php echo esc_url(add_query_arg(array_merge($lvl_base, ['lvl' => 'error']), admin_url('admin.php'))); ?>"
                               style="text-decoration: none; padding: 3px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; background: <?php echo $nivel === 'error' ? '#dc2626' : '#fee2e2'; ?>; color: <?php echo $nivel === 'error' ? '#fff' : '#b91c1c'; ?>; border: 1px solid #fca5a5;">
                                ❌ Erros: <?php echo number_format_i18n($level_counts['error']); ?>
                            </a>
                            <a href="<?php echo esc_url(add_query_arg(array_merge($lvl_base, ['lvl' => 'warning']), admin_url('admin.php'))); ?>"
                               style="text-decoration: none; padding: 3px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; background: <?php echo $nivel === 'warning' ? '#d97706' : '#fef3c7'; ?>; color: <?php echo $nivel === 'warning' ? '#fff' : '#b45309'; ?>; border: 1px solid #fcd34d;">
                                ⚠️ Avisos: <?php echo number_format_i18n($level_counts['warning']); ?>
                            </a>
                            <a href="<?php echo esc_url(add_query_arg(array_merge($lvl_base, ['lvl' => 'info']), admin_url('admin.php'))); ?>"
                               style="text-decoration: none; padding: 3px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; background: <?php echo $nivel === 'info' ? '#0284c7' : '#e0f2fe'; ?>; color: <?php echo $nivel === 'info' ? '#fff' : '#0369a1'; ?>; border: 1px solid #7dd3fc;">
                                ℹ️ Info: <?php echo number_format_i18n($level_counts['info']); ?>
                            </a>
                        </div>
                    </div>

                    <div class="li-filter-row" style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                        <div style="position: relative; flex: 1; min-width: 240px; max-width: 380px;">
                            <span class="dashicons dashicons-search" style="position: absolute; left: 8px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 16px;"></span>
                            <input type="text" name="s" value="<?php echo esc_attr($search ?: ($lead_id ? '#' . $lead_id : '')); ?>" placeholder="Buscar por Lead ID (#22733), telefone, texto..." style="width: 100%; padding-left: 30px; height: 32px; font-size: 13px;">
                        </div>

                        <select name="cat" style="height: 32px;">
                            <option value="">Todas as Categorias</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo esc_attr($cat); ?>" <?php selected($categoria, $cat); ?>><?php echo esc_html($cat); ?></option>
                            <?php endforeach; ?>
                        </select>

                        <select name="lvl" style="height: 32px;">
                            <option value="">Todos os Níveis</option>
                            <option value="info" <?php selected($nivel, 'info'); ?>>Info</option>
                            <option value="warning" <?php selected($nivel, 'warning'); ?>>Aviso (Warning)</option>
                            <option value="error" <?php selected($nivel, 'error'); ?>>Erro (Error)</option>
                            <option value="debug" <?php selected($nivel, 'debug'); ?>>Debug</option>
                        </select>

                        <button type="submit" class="button button-primary" style="height: 32px; display: inline-flex; align-items: center; gap: 4px;">
                            <span class="dashicons dashicons-filter" style="font-size: 15px; width: 15px; height: 15px;"></span> Filtrar Logs
                        </button>
                        <?php if (!empty($categoria) || !empty($nivel) || !empty($search) || !empty($lead_id) || !empty($periodo)): ?>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=lead-intelligence-logs')); ?>" class="button" style="height: 32px; line-height: 30px;">Limpar</a>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($lead_id)): ?>
                        <div style="margin-top: 8px; font-size: 12px; color: #1d4ed8; display: flex; align-items: center; gap: 6px;">
                            <span class="dashicons dashicons-info" style="font-size: 16px; width: 16px; height: 16px;"></span>
                            <span>Exibindo histórico de eventos do <strong>Lead #<?php echo esc_html($lead_id); ?></strong>.</span>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=lead-intelligence-leads&s=' . $lead_id)); ?>" target="_blank" class="button button-small" style="font-size: 11px; padding: 0 6px; height: 22px; line-height: 20px;">Ver Lead no Painel &rarr;</a>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=lead-intelligence-logs')); ?>" style="color: #dc2626; text-decoration: none; margin-left: 6px;">&times; Remover filtro</a>
                        </div>
                    <?php endif; ?>
                </form>
            </div>

            <!-- TABELA DE LOGS -->
            <div class="li-card" style="padding: 0; overflow-x: auto;">
                <table class="wp-list-table widefat fixed striped li-table">
                    <thead>
                        <tr>
                            <th style="width: 70px;">ID</th>
                            <th style="width: 140px;">Data/Hora</th>
                            <th style="width: 100px;">Nível</th>
                            <th style="width: 130px;">Categoria</th>
                            <th>Mensagem</th>
                            <th style="width: 180px;">Contexto / Detalhes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($logs)): ?>
                            <tr>
                                <td colspan="6" style="text-align: center; padding: 40px; color: #64748b;">
                                    Nenhum registro de log encontrado.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($logs as $log): ?>
                                <tr>
                                    <td>#<?php echo esc_html($log->id); ?></td>
                                    <td style="font-size: 12px; color: #475569;">
                                        <?php echo esc_html(date_i18n('d/m/Y H:i:s', strtotime($log->created_at))); ?>
                                    </td>
                                    <td>
                                        <?php
                                        $badge = 'li-status-cinza';
                                        if ($log->nivel === 'info') $badge = 'li-status-pendente';
                                        if ($log->nivel === 'warning') $badge = 'li-status-aviso';
                                        if ($log->nivel === 'error') $badge = 'li-status-desqualificado';
                                        if ($log->nivel === 'debug') $badge = 'li-status-debug';
                                        ?>
                                        <span class="li-badge <?php echo esc_attr($badge); ?>"><?php echo esc_html(strtoupper($log->nivel)); ?></span>
                                    </td>
                                    <td><strong><?php echo esc_html($log->categoria); ?></strong></td>
                                    <td>
                                        <?php
                                        $msg_raw = $log->mensagem;
                                        $msg_html = esc_html($msg_raw);
                                        $msg_html = preg_replace_callback('/#(\d{2,})/', function($m) {
                                            $lid = $m[1];
                                            $url = esc_url(admin_url('admin.php?page=lead-intelligence-logs&lead_id=' . $lid));
                                            $lead_view_url = esc_url(admin_url('admin.php?page=lead-intelligence-leads&s=' . $lid));
                                            return '<span style="display:inline-flex; align-items:center; gap:3px; background:#eff6ff; border:1px solid #bfdbfe; border-radius:4px; padding:1px 5px; font-weight:700; font-size:11px;" title="Lead #' . $lid . '">'
                                                 . '<a href="' . $url . '" style="color:#1d4ed8; text-decoration:none;" title="Ver todos os logs do Lead #' . $lid . '">#' . $lid . '</a>'
                                                 . '<a href="' . $lead_view_url . '" target="_blank" style="color:#94a3b8; text-decoration:none; margin-left:2px; font-size:10px;" title="Abrir Lead #' . $lid . ' na lista de Leads">↗</a>'
                                                 . '</span>';
                                        }, $msg_html);
                                        echo $msg_html;
                                        ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($log->contexto)): ?>
                                            <textarea id="li-log-data-<?php echo esc_attr($log->id); ?>" style="display:none;"><?php echo esc_textarea($log->contexto); ?></textarea>
                                            <button type="button" 
                                                    class="button button-small li-btn-view-json" 
                                                    data-log-id="<?php echo esc_attr($log->id); ?>"
                                                    data-log-cat="<?php echo esc_attr($log->categoria); ?>"
                                                    data-log-lvl="<?php echo esc_attr($log->nivel); ?>"
                                                    data-log-time="<?php echo esc_attr(date_i18n('d/m/Y H:i:s', strtotime($log->created_at))); ?>"
                                                    data-log-msg="<?php echo esc_attr($log->mensagem); ?>"
                                                    style="display: inline-flex; align-items: center; gap: 4px; font-size: 11px; font-weight: 600; color: #1a73e8; border-color: #dadce0; background: #ffffff; cursor: pointer; padding: 3px 8px; border-radius: 4px;">
                                                🔍 Ver JSON
                                            </button>
                                        <?php else: ?>
                                            <span style="color: #94a3b8; font-size: 12px;">-</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- PAGINAÇÃO -->
            <?php if ($total_pages > 1): ?>
                <div class="li-pagination">
                    <span>Página <?php echo $page; ?> de <?php echo $total_pages; ?> (<?php echo number_format_i18n($total); ?> registros)</span>
                    <div class="li-pagination-links">
                        <?php
                        $pag_base = ['cat' => $categoria, 'lvl' => $nivel];
                        if (!empty($search)) $pag_base['s'] = $search;
                        if (!empty($lead_id)) $pag_base['lead_id'] = $lead_id;
                        if (!empty($periodo)) $pag_base['periodo'] = $periodo;
                        if ($periodo === 'custom') {
                            if (!empty($input_from)) $pag_base['from'] = $input_from;
                            if (!empty($input_to))   $pag_base['to']   = $input_to;
                        }
                        $window_start = max(1, $page - 3);
                        $window_end   = min($total_pages, $page + 3);
                        if ($window_start > 1): ?>
                            <a href="<?php echo esc_url(add_query_arg(array_merge($pag_base, ['paged' => 1]))); ?>" class="button">1</a>
                            <?php if ($window_start > 2): ?><span style="padding: 0 4px; color: #94a3b8;">...</span><?php endif; ?>
                        <?php endif; ?>
                        <?php for ($i = $window_start; $i <= $window_end; $i++): ?>
                            <a href="<?php echo esc_url(add_query_arg(array_merge($pag_base, ['paged' => $i]))); ?>" class="button <?php echo ($i === $page) ? 'button-primary' : ''; ?>">
                                <?php echo $i; ?>
                            </a>
                        <?php endfor; ?>
                        <?php if ($window_end < $total_pages): ?>
                            <?php if ($window_end < $total_pages - 1): ?><span style="padding: 0 4px; color: #94a3b8;">...</span><?php endif; ?>
                            <a href="<?php echo esc_url(add_query_arg(array_merge($pag_base, ['paged' => $total_pages]))); ?>" class="button"><?php echo $total_pages; ?></a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- MODAL DE VISUALIZAÇÃO DO JSON (ESTILO GOOGLE ADS) -->
            <div id="li-json-modal" style="display: none; position: fixed; inset: 0; background: rgba(32, 33, 36, 0.6); z-index: 999999; align-items: center; justify-content: center; padding: 20px; backdrop-filter: blur(2px);">
                <div style="background: #ffffff; border-radius: 8px; width: 100%; max-width: 600px; max-height: 90vh; display: flex; flex-direction: column; box-shadow: 0 8px 28px rgba(0, 0, 0, 0.28); overflow: hidden; border: 1px solid #dadce0; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
                    
                    <!-- Header do Modal -->
                    <div style="padding: 20px 24px 14px 24px; display: flex; justify-content: space-between; align-items: flex-start; gap: 16px;">
                        <div>
                            <div style="font-size: 14px; color: #5f6368; line-height: 1.5; font-weight: 400;">
                                Compare esses dados com aqueles que você recebeu no sistema de gerenciamento de dados
                            </div>
                            <div id="li-modal-meta-info" style="font-size: 12px; color: #80868b; margin-top: 6px; display: flex; align-items: center; gap: 8px;"></div>
                        </div>
                        <button type="button" id="li-modal-close" style="background: transparent; border: none; font-size: 22px; line-height: 1; cursor: pointer; color: #5f6368; padding: 2px 6px; border-radius: 4px; margin-top: -2px;" title="Fechar">&times;</button>
                    </div>

                    <!-- Mensagem do Log (se houver) -->
                    <div id="li-modal-msg-wrapper" style="padding: 0 24px 12px 24px; display: none;">
                        <div style="font-size: 12px; color: #3c4043; background: #f8f9fa; border: 1px solid #e8eaed; border-radius: 4px; padding: 8px 12px;">
                            <strong style="color: #202124;">Mensagem:</strong> <span id="li-modal-msg-container"></span>
                        </div>
                    </div>

                    <!-- Corpo com JSON Formatado estilo Google Ads -->
                    <div style="padding: 0 24px 14px 24px; flex: 1; overflow: hidden; display: flex; flex-direction: column;">
                        <div style="border: 1px solid #dadce0; border-radius: 4px; background: #ffffff; padding: 14px 16px; overflow: auto; max-height: 440px; box-shadow: inset 0 1px 2px rgba(0,0,0,0.04);">
                            <pre id="li-modal-json-pre" style="margin: 0; color: #202124; font-family: 'Roboto Mono', Menlo, Consolas, Monaco, monospace; font-size: 13px; line-height: 1.6; white-space: pre; tab-size: 2; font-weight: 400;"></pre>
                        </div>
                    </div>

                    <!-- Rodapé com Link de Cópia estilo Google Ads -->
                    <div style="padding: 6px 24px 20px 24px; display: flex; justify-content: space-between; align-items: center;">
                        <button type="button" id="li-modal-copy-btn" style="background: none; border: none; padding: 0; color: #1a73e8; font-size: 14px; font-weight: 500; cursor: pointer; text-decoration: none; outline: none; font-family: inherit; transition: color 0.2s;">
                            Copiar para a área de transferência
                        </button>
                        <button type="button" style="background: #ffffff; border: 1px solid #dadce0; border-radius: 4px; color: #3c4043; font-size: 13px; font-weight: 500; padding: 6px 14px; cursor: pointer;" onclick="document.getElementById('li-json-modal').style.display='none';">
                            Fechar
                        </button>
                    </div>
                </div>
            </div>

            <!-- SCRIPT JS DO MODAL DE LOGS -->
            <script>
            jQuery(document).ready(function($) {
                var $modal = $('#li-json-modal');

                function decodeHtmlEntities(str) {
                    if (!str) return '';
                    var txt = document.createElement('textarea');
                    txt.innerHTML = str;
                    var val = txt.value;
                    // Se houver codificação dupla (&amp;quot; ou &quot;)
                    if (val.indexOf('&quot;') !== -1 || val.indexOf('&amp;') !== -1 || val.indexOf('&#039;') !== -1) {
                        txt.innerHTML = val;
                        val = txt.value;
                    }
                    // Substituição de garantia para aspas residuais
                    return val.replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
                }

                function formatJsonPayload(raw) {
                    if (!raw) return '{}';
                    var decoded = decodeHtmlEntities(raw).trim();
                    
                    try {
                        var parsed = JSON.parse(decoded);
                        // Se o resultado do parse ainda for string (caso tenha sido serializado duas vezes)
                        if (typeof parsed === 'string') {
                            try {
                                parsed = JSON.parse(parsed);
                            } catch (e2) {}
                        }
                        return JSON.stringify(parsed, null, 2);
                    } catch (err) {
                        // Tenta uma limpeza mais agressiva de quebras/aspas caso venha de log de texto
                        try {
                            var clean = decoded.replace(/\\"/g, '"');
                            var parsed3 = JSON.parse(clean);
                            return JSON.stringify(parsed3, null, 2);
                        } catch (err2) {
                            return decoded;
                        }
                    }
                }

                $(document).on('click', '.li-btn-view-json', function(e) {
                    e.preventDefault();
                    var logId   = $(this).data('log-id');
                    var logCat  = $(this).data('log-cat');
                    var logLvl  = $(this).data('log-lvl');
                    var logTime = $(this).data('log-time');
                    var logMsg  = $(this).data('log-msg');
                    var rawVal  = $('#li-log-data-' + logId).val();

                    $('#li-modal-meta-info').html('Log #' + logId + ' &bull; ' + logCat + ' &bull; ' + logTime);

                    if (logMsg && logMsg.trim().length > 0) {
                        $('#li-modal-msg-container').text(logMsg);
                        $('#li-modal-msg-wrapper').show();
                    } else {
                        $('#li-modal-msg-wrapper').hide();
                    }

                    var formatted = formatJsonPayload(rawVal);
                    $('#li-modal-json-pre').text(formatted);

                    $modal.css('display', 'flex');
                });

                $('#li-modal-close').on('click', function() {
                    $modal.hide();
                });

                $modal.on('click', function(e) {
                    if ($(e.target).is($modal)) {
                        $modal.hide();
                    }
                });

                $(document).on('keydown', function(e) {
                    if (e.key === 'Escape' && $modal.is(':visible')) {
                        $modal.hide();
                    }
                });

                $('#li-modal-copy-btn').on('click', function() {
                    var textToCopy = $('#li-modal-json-pre').text();
                    var $btn = $(this);
                    navigator.clipboard.writeText(textToCopy).then(function() {
                        var oldText = $btn.text();
                        $btn.text('✔ Copiado para a área de transferência!').css('color', '#137333');
                        setTimeout(function() {
                            $btn.text('Copiar para a área de transferência').css('color', '#1a73e8');
                        }, 2200);
                    }).catch(function() {
                        var textarea = document.createElement('textarea');
                        textarea.value = textToCopy;
                        document.body.appendChild(textarea);
                        textarea.select();
                        document.execCommand('copy');
                        document.body.removeChild(textarea);
                        $btn.text('✔ Copiado para a área de transferência!').css('color', '#137333');
                        setTimeout(function() {
                            $btn.text('Copiar para a área de transferência').css('color', '#1a73e8');
                        }, 2200);
                    });
                });
            });
            </script>

        <script>
        function liCopyFilteredLogs(btn) {
            var el = document.getElementById('li-filtered-logs-export');
            if (!el) return;
            var text = el.value || '';
            var oldHtml = btn.innerHTML;
            function markCopied() {
                btn.innerHTML = '✅ Logs Copiados! Cole no Chat (Ctrl+V)';
                setTimeout(function() { btn.innerHTML = oldHtml; }, 3500);
            }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(markCopied).catch(function() {
                    var ta = document.createElement('textarea');
                    ta.value = text;
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand('copy');
                    document.body.removeChild(ta);
                    markCopied();
                });
            } else {
                var ta = document.createElement('textarea');
                ta.value = text;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
                markCopied();
            }
        }

        function liCopyDiagnostic(btn) {
            var oldHtml = btn.innerHTML;
            btn.innerHTML = '<span class="dashicons dashicons-update" style="animation: rotation 2s infinite linear; font-size:17px; width:17px; height:17px;"></span> Coletando dados da Caixa-Preta...';
            btn.disabled = true;

            jQuery.post(ajaxurl, {
                action: 'li_get_diagnostic_report',
                nonce: '<?php echo wp_create_nonce("li_diagnostic_nonce"); ?>'
            }, function(res) {
                btn.disabled = false;
                if (res && res.success && res.data && res.data.text) {
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(res.data.text).then(function() {
                            btn.innerHTML = '✅ Copiado com Sucesso! Cole no Chat com a IA (Ctrl+V)';
                            btn.style.background = '#059669';
                            btn.style.borderColor = '#047857';
                            setTimeout(function() {
                                btn.innerHTML = oldHtml;
                                btn.style.background = '#4f46e5';
                                btn.style.borderColor = '#4338ca';
                            }, 4500);
                        }).catch(function() {
                            prompt("Copie o texto de diagnóstico abaixo:", res.data.text);
                            btn.innerHTML = oldHtml;
                        });
                    } else {
                        prompt("Copie o texto de diagnóstico abaixo:", res.data.text);
                        btn.innerHTML = oldHtml;
                    }
                } else {
                    alert("Erro ao obter diagnóstico: " + ((res && res.data) ? res.data : 'Falha na resposta do servidor'));
                    btn.innerHTML = oldHtml;
                }
            }).fail(function() {
                btn.disabled = false;
                alert("Erro na requisição AJAX ao servidor.");
                btn.innerHTML = oldHtml;
            });
        }
        </script>
        <style>
        @keyframes rotation { from { transform: rotate(0deg); } to { transform: rotate(359deg); } }
        </style>

        </div>
        <?php
    }

        
}
