<?php
namespace LeadIntelligence\Admin\Controllers;

use LeadIntelligence\Database\DbSchema;
use LeadIntelligence\Database\LeadRepository;
use LeadIntelligence\PhoneNormalizer;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Controller Administrativo dedicado ao Google Ads (Design Padrão WordPress)
 */
class GoogleAdsController {

    public static function render() {
        global $wpdb;
        $table = DbSchema::get_leads_table();

        // 1. Tratamento de Período (Padrão: Hoje, ou Todo se houver pesquisa ativa)
        $custom_from      = isset($_GET['from']) ? sanitize_text_field(wp_unslash($_GET['from'])) : '';
        $custom_to        = isset($_GET['to']) ? sanitize_text_field(wp_unslash($_GET['to'])) : '';
        $search_term      = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $filter_status    = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : '';
        $filter_utm       = isset($_GET['utm']) ? sanitize_text_field(wp_unslash($_GET['utm'])) : '';
        $has_custom_dates = (!empty($custom_from) || !empty($custom_to));
        $is_period_fixed  = !empty($_GET['li_explicit_period']);

        if ($has_custom_dates) {
            $periodo = 'custom';
        } elseif (isset($_GET['periodo']) && $_GET['periodo'] !== '') {
            $periodo = sanitize_text_field(wp_unslash($_GET['periodo']));
            if (!empty($search_term) && $periodo === 'today' && !$is_period_fixed) {
                $periodo = 'all';
            }
        } else {
            $periodo = !empty($search_term) ? 'all' : 'today';
        }

        // Cálculo de datas
        $now = current_time('mysql');
        $date_start = '';
        $date_end   = $now;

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
                break;
            case '30d':
                $date_start = wp_date('Y-m-d 00:00:00', strtotime('-30 days'));
                break;
            case 'month':
                $date_start = wp_date('Y-m-01 00:00:00');
                break;
            case 'custom':
                if (!empty($custom_from) && !empty($custom_to)) {
                    $date_start = $custom_from . ' 00:00:00';
                    $date_end   = $custom_to . ' 23:59:59';
                } elseif (!empty($custom_from)) {
                    $date_start = $custom_from . ' 00:00:00';
                    $date_end   = $custom_from . ' 23:59:59';
                } elseif (!empty($custom_to)) {
                    $date_end   = $custom_to . ' 23:59:59';
                }
                break;
            case 'all':
            default:
                $date_start = '';
                $date_end   = '';
                break;
        }

        // Construção da Query Segura (Abrange Google Ads de site e formulários Google Lead Form)
        $gads_web  = LeadRepository::get_channel_sql_condition('google_ads');
        $gads_form = LeadRepository::get_channel_sql_condition('google_lead_form');
        $google_condition = "({$gads_web} OR {$gads_form})";
        $where_conditions = ["1=1", $google_condition];
        $params = [];

        if (!empty($date_start)) {
            $where_conditions[] = "data_cadastro >= %s";
            $params[] = $date_start;
        }
        if (!empty($date_end)) {
            $where_conditions[] = "data_cadastro <= %s";
            $params[] = $date_end;
        }

        // Expressão SQL segura (sem %) para extrair a UTM efetiva (coluna utm_source ou fallback na query da pagina_origem)
        $utm_sql_expr = "CASE WHEN utm_source IS NOT NULL AND TRIM(utm_source) != '' THEN TRIM(utm_source) WHEN pagina_origem IS NOT NULL AND LOCATE('utm_source=', pagina_origem) > 0 THEN TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(pagina_origem, 'utm_source=', -1), '&', 1)) ELSE '' END";

        // Resumo de Leads por UTM no Período (antes do filtro específico de UTM, para manter todas as opções visíveis)
        $where_period_sql = implode(' AND ', $where_conditions);
        $utm_breakdown_query = "SELECT 
            ({$utm_sql_expr}) AS utm_key,
            COUNT(*) AS total,
            SUM(CASE WHEN (qualificacao_status = 'qualificado' OR etapa_funil LIKE '%%venda%%' OR etapa_funil LIKE '%%matr%%') THEN 1 ELSE 0 END) AS vendas
            FROM {$table}
            WHERE {$where_period_sql}
            GROUP BY utm_key
            ORDER BY total DESC, utm_key ASC";
        $utm_breakdown = !empty($params)
            ? $wpdb->get_results($wpdb->prepare($utm_breakdown_query, $params))
            : $wpdb->get_results(str_replace('%%', '%', $utm_breakdown_query));
        $utm_breakdown = is_array($utm_breakdown) ? $utm_breakdown : [];

        $total_period_all_utms = 0;
        foreach ($utm_breakdown as $ub) {
            $total_period_all_utms += (int) $ub->total;
        }

        // Condições de Métricas (incluindo filtro de UTM quando selecionado)
        $metrics_where  = $where_conditions;
        $metrics_params = $params;

        if ($filter_utm !== '') {
            if ($filter_utm === '__sem_utm__') {
                $metrics_where[] = "({$utm_sql_expr}) = ''";
            } else {
                $metrics_where[] = "({$utm_sql_expr}) = %s";
                $metrics_params[] = $filter_utm;
            }
        }

        // Métricas Globais do Canal no Período (ou da UTM filtrada)
        $where_metrics_sql = implode(' AND ', $metrics_where);
        $metrics_query = "SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN (qualificacao_status = 'qualificado' OR etapa_funil LIKE '%%venda%%' OR etapa_funil LIKE '%%matr%%') THEN 1 ELSE 0 END) as qualificados,
            SUM(CASE WHEN qualificacao_status = 'nao_qualificado' THEN 1 ELSE 0 END) as desqualificados,
            SUM(CASE WHEN qualificacao_status = 'pendente' THEN 1 ELSE 0 END) as pendentes
            FROM {$table} WHERE {$where_metrics_sql}";

        $metrics = !empty($metrics_params)
            ? $wpdb->get_row($wpdb->prepare($metrics_query, $metrics_params))
            : $wpdb->get_row(str_replace('%%', '%', $metrics_query));

        $total_leads = $metrics ? (int) $metrics->total : 0;
        $vendas      = $metrics ? (int) $metrics->qualificados : 0;
        $desq        = $metrics ? (int) $metrics->desqualificados : 0;
        $pendentes   = max(0, $total_leads - $vendas - $desq);
        $taxa        = $total_leads > 0 ? round(($vendas / $total_leads) * 100, 1) : 0;

        // Filtros Adicionais para Listagem de Leads (Busca e Status)
        $list_where = $metrics_where;
        $list_params = $metrics_params;

        if (!empty($search_term)) {
            $like = '%' . $wpdb->esc_like(trim($search_term)) . '%';
            $list_where[] = "(nome LIKE %s OR email LIKE %s OR telefone LIKE %s OR telefone_normalizado LIKE %s OR utm_source LIKE %s OR utm_campaign LIKE %s OR utm_term LIKE %s OR leadid LIKE %s OR instancia LIKE %s OR polo LIKE %s)";
            $list_params = array_merge($list_params, [$like, $like, $like, $like, $like, $like, $like, $like, $like, $like]);
        }

        if (!empty($filter_status)) {
            if ($filter_status === 'venda') {
                $like_v = '%' . $wpdb->esc_like('venda') . '%';
                $like_m = '%' . $wpdb->esc_like('matr') . '%';
                $list_where[] = "(qualificacao_status = 'qualificado' OR etapa_funil LIKE %s OR etapa_funil LIKE %s)";
                $list_params = array_merge($list_params, [$like_v, $like_m]);
            } elseif ($filter_status === 'desqualificado') {
                $like_d = '%' . $wpdb->esc_like('desq') . '%';
                $list_where[] = "(qualificacao_status = 'nao_qualificado' OR etapa_funil LIKE %s)";
                $list_params[] = $like_d;
            } elseif ($filter_status === 'pendente') {
                $like_v = '%' . $wpdb->esc_like('venda') . '%';
                $like_m = '%' . $wpdb->esc_like('matr') . '%';
                $list_where[] = "(qualificacao_status = 'pendente' AND (etapa_funil IS NULL OR (etapa_funil NOT LIKE %s AND etapa_funil NOT LIKE %s)))";
                $list_params = array_merge($list_params, [$like_v, $like_m]);
            }
        }

        $list_sql = implode(' AND ', $list_where);
        $count_query = "SELECT COUNT(*) FROM {$table} WHERE {$list_sql}";
        $total_filtered = !empty($list_params)
            ? (int) $wpdb->get_var($wpdb->prepare($count_query, $list_params))
            : (int) $wpdb->get_var($count_query);

        $query_leads = "SELECT * FROM {$table} WHERE {$list_sql} ORDER BY id DESC LIMIT 150";
        $leads = !empty($list_params) ? $wpdb->get_results($wpdb->prepare($query_leads, $list_params)) : $wpdb->get_results($query_leads);
        $leads = is_array($leads) ? $leads : [];

        $sync_feedback = null;
        if (isset($_POST['li_sync_gads_channel'])) {
            $nonce_valid = isset($_POST['li_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['li_nonce'])), 'li_gads_channel_sync');
            if (!$nonce_valid && !current_user_can('manage_options')) {
                wp_die(__('Permissão negada ou sessão expirada.', 'lead-intelligence'));
            }
            $sync_feedback = \LeadIntelligence\GoogleAds\GoogleAdsClient::sync_campaign_costs();
        }

        if (isset($_POST['li_gads_run_sheets_sync'])) {
            $nonce_valid = isset($_POST['li_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['li_nonce'])), 'li_gads_sync_now_verify');
            if (!$nonce_valid && !current_user_can('manage_options')) {
                wp_die(__('Permissão negada ou sessão expirada. Recarregue a página e tente novamente.', 'lead-intelligence'));
            }
            $res = \LeadIntelligence\Qualification\GoogleSheetsSync::run_sync('google_ads', true);
            \LeadIntelligence\Database\DbSchema::recalibrate_funnel_and_qualification();
            \LeadIntelligence\Database\DbSchema::unify_and_enrich_leads_by_phone();
            if (is_wp_error($res)) {
                $sync_feedback = ['success' => false, 'message' => $res->get_error_message()];
            } else {
                $sync_feedback = ['success' => true, 'message' => $res['message']];
            }
        }

        if (isset($_POST['li_unify_all_leads'])) {
            $nonce_valid = isset($_POST['li_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['li_nonce'])), 'li_gads_unify_verify');
            if (!$nonce_valid && !current_user_can('manage_options')) {
                wp_die(__('Permissão negada ou sessão expirada.', 'lead-intelligence'));
            }
            $merged = \LeadIntelligence\Database\DbSchema::unify_and_enrich_leads_by_phone();
            \LeadIntelligence\Database\DbSchema::recalibrate_funnel_and_qualification();
            $sync_feedback = ['success' => true, 'message' => "Unificação concluída! {$merged} registros foram atualizados e enriquecidos com status da planilha e formulários."];
        }

        $settings = \LeadIntelligence\Admin\Settings::get_settings();
        $is_gads_connected = !empty($settings['google_ads_connected']) && !empty($settings['google_ads_refresh_token']);
        $is_gsheets_connected = \LeadIntelligence\Qualification\GoogleSheetsClient::is_connected();
        $gsheet_settings = \LeadIntelligence\Qualification\GoogleSheetsSync::get_source_settings('google_ads');
        $has_gsheet_configured = $is_gsheets_connected && !empty($gsheet_settings['spreadsheet_id']);

        // Investimento e Custos do Período
        $investimento = LeadRepository::get_total_cost('google_ads', $date_start, $date_end);
        $cpl          = ($total_leads > 0 && $investimento > 0) ? round($investimento / $total_leads, 2) : 0.00;
        $cpv          = ($vendas > 0 && $investimento > 0) ? round($investimento / $vendas, 2) : 0.00;
        $campanhas_custos = LeadRepository::get_campaign_costs_summary('google_ads', $date_start, $date_end);

        $input_from = !empty($custom_from) ? $custom_from : (!empty($date_start) ? substr($date_start, 0, 10) : '');
        $input_to   = !empty($custom_to) ? $custom_to : (!empty($date_end) ? substr($date_end, 0, 10) : '');
        ?>
        <div class="wrap li-wrap">
            <!-- CABEÇALHO PADRÃO WORDPRESS -->
            <div class="li-header" style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 15px; margin-bottom: 20px;">
                <div>
                    <h2 style="display: flex; align-items: center; gap: 10px;">
                        <svg viewBox="0 0 24 24" width="28" height="28" fill="none">
                            <path fill="#4285F4" d="M23.745 12.27c0-.7-.06-1.4-.19-2.07H12v4.51h6.6c-.29 1.52-1.14 2.82-2.4 3.68v3.05h3.88c2.27-2.09 3.665-5.17 3.665-9.17Z"/>
                            <path fill="#34A853" d="M12 24c3.24 0 5.95-1.08 7.93-2.91l-3.88-3.05c-1.08.72-2.45 1.16-4.05 1.16-3.12 0-5.77-2.1-6.72-4.93H1.25v3.15C3.26 21.36 7.33 24 12 24Z"/>
                            <path fill="#FBBC05" d="M5.28 14.27c-.25-.72-.38-1.49-.38-2.27s.13-1.55.38-2.27V6.58H1.25C.45 8.18 0 10.03 0 12s.45 3.82 1.25 5.42l4.03-3.15Z"/>
                            <path fill="#EA4335" d="M12 4.75c1.77 0 3.35.61 4.6 1.8l3.42-3.42C17.95 1.19 15.24 0 12 0 7.33 0 3.26 2.64 1.25 6.58l4.03 3.15c.95-2.83 3.6-4.98 6.72-4.98Z"/>
                        </svg>
                        Lead Intelligence &bull; Google Ads
                    </h2>
                    <p class="li-subtitle">Performance, investimento e qualidade dos contatos gerados via Rede de Pesquisa, Display e campanhas Google.</p>
                </div>

                <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                    <?php if ($has_gsheet_configured): ?>
                        <form method="post" action="" style="display: inline;">
                            <?php wp_nonce_field('li_gads_sync_now_verify', 'li_nonce'); ?>
                            <button type="submit" name="li_gads_run_sheets_sync" value="1" class="button button-primary" style="display: inline-flex; align-items: center; gap: 6px; background: #059669; border-color: #047857;" title="Puxa os status atualizados diretamente da sua planilha Google Sheets">
                                <span class="dashicons dashicons-update"></span> Sincronizar Google Sheets
                            </button>
                        </form>
                    <?php else: ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=lead-intelligence-import&tab=google_sheets')); ?>" class="button button-primary" style="display: inline-flex; align-items: center; gap: 6px; background: #059669; border-color: #047857;" title="Conecte ou informe a URL da sua planilha do Google Sheets">
                            <span class="dashicons dashicons-media-spreadsheet"></span> Conectar Planilha Google
                        </a>
                    <?php endif; ?>

                    <form method="post" action="" style="display: inline;">
                        <?php wp_nonce_field('li_gads_unify_verify', 'li_nonce'); ?>
                        <button type="submit" name="li_unify_all_leads" value="1" class="button button-secondary" style="display: inline-flex; align-items: center; gap: 6px;" title="Unifica dados cruzados por telefone e e-mail e recalibra status">
                            <span class="dashicons dashicons-randomize"></span> Unificar com Planilha
                        </button>
                    </form>

                    <?php if ($is_gads_connected): ?>
                        <form method="post" action="" style="display: inline;">
                            <?php wp_nonce_field('li_gads_channel_sync', 'li_nonce'); ?>
                            <button type="submit" name="li_sync_gads_channel" value="1" class="button button-secondary" style="display: inline-flex; align-items: center; gap: 6px;">
                                <span class="dashicons dashicons-chart-line"></span> Gastos API
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($sync_feedback): ?>
                <div class="notice <?php echo $sync_feedback['success'] ? 'notice-success' : 'notice-error'; ?> is-dismissible" style="margin-bottom: 20px;">
                    <p><strong><?php echo $sync_feedback['success'] ? '✔' : '❌'; ?></strong> <?php echo esc_html($sync_feedback['message']); ?></p>
                </div>
            <?php endif; ?>

            <?php if ($pendentes > 0 && !$has_gsheet_configured): ?>
                <div class="notice notice-info" style="margin-bottom: 20px; border-left-color: #0284c7; padding: 12px 18px;">
                    <p style="margin: 0; font-size: 13px; color: #0369a1; line-height: 1.5;">
                        ℹ️ <strong>Identificação de Qualificação de Leads:</strong> Os leads são capturados em tempo real pelos formulários do Elementor como <code>Formulário Enviado (Pendente)</code>. Para trazer os status comerciais exatos da sua planilha (ex: <em>Perda</em>, <em>Desqualificado</em>, <em>Tentativa de Contato</em>, <em>Venda</em>), conecte o link da sua planilha em <a href="<?php echo esc_url(admin_url('admin.php?page=lead-intelligence-import&tab=google_sheets')); ?>" style="font-weight: 700; color: #0284c7;">Importar Planilha &rarr; Google Sheets</a> ou faça o cruzamento em <a href="<?php echo esc_url(admin_url('admin.php?page=lead-intelligence-import&tab=elementor_cross')); ?>" style="font-weight: 700; color: #0284c7;">Cruzamento Elementor vs Qualificados</a>.
                    </p>
                </div>
            <?php endif; ?>

            <!-- CARDS DE MÉTRICAS (GRID PADRÃO DO PLUGIN) -->
            <div class="li-metric-grid" style="margin-bottom: 20px;">
                <div class="li-metric-card" style="border-left: 4px solid #4285F4;">
                    <span class="li-metric-label">Leads Google Ads</span>
                    <span class="li-metric-value" style="color: #4285F4;"><?php echo number_format_i18n($total_leads); ?></span>
                    <span class="li-metric-sub">
                        <?php if ($filter_utm !== ''): ?>
                            UTM: <strong><?php echo esc_html($filter_utm === '__sem_utm__' ? 'Sem UTM' : $filter_utm); ?></strong>
                        <?php else: ?>
                            Captação no período
                        <?php endif; ?>
                    </span>
                </div>
                <div class="li-metric-card li-card-success" style="border-left: 4px solid #10b981;">
                    <span class="li-metric-label">Vendas / Matrículas</span>
                    <span class="li-metric-value" style="color: #10b981;"><?php echo number_format_i18n($vendas); ?></span>
                    <span class="li-metric-sub">Alunos confirmados</span>
                </div>
                <div class="li-metric-card" style="border-left: 4px solid #14b8a6;">
                    <span class="li-metric-label">Taxa de Conversão</span>
                    <span class="li-metric-value" style="color: #0d9488;"><?php echo esc_html($taxa); ?>%</span>
                    <span class="li-metric-sub">Eficiência de fechamento</span>
                </div>
                <div class="li-metric-card" style="border-left: 4px solid #0284c7;">
                    <span class="li-metric-label">Investimento Total</span>
                    <span class="li-metric-value" style="color: #0369a1;">R$ <?php echo number_format($investimento, 2, ',', '.'); ?></span>
                    <span class="li-metric-sub"><?php echo $is_gads_connected ? 'Via Google Ads API' : 'Configure a API de Gastos'; ?></span>
                </div>
                <div class="li-metric-card" style="border-left: 4px solid #8b5cf6;">
                    <span class="li-metric-label">CPL Real</span>
                    <span class="li-metric-value" style="color: #7c3aed;">
                        <?php echo $cpl > 0 ? 'R$ ' . number_format($cpl, 2, ',', '.') : '<span style="color:#94a3b8; font-size:16px;">--</span>'; ?>
                    </span>
                    <span class="li-metric-sub">Custo Médio por Lead</span>
                </div>
                <div class="li-metric-card" style="border-left: 4px solid #059669;">
                    <span class="li-metric-label">Custo por Matrícula</span>
                    <span class="li-metric-value" style="color: #047857;">
                        <?php echo $cpv > 0 ? 'R$ ' . number_format($cpv, 2, ',', '.') : '<span style="color:#94a3b8; font-size:16px;">--</span>'; ?>
                    </span>
                    <span class="li-metric-sub">Custo de Aquisição (CAC)</span>
                </div>
            </div>

            <!-- CARD DE FILTRO LIMPO (ESTILO WORDPRESS) -->
            <div class="li-card" style="margin-bottom: 20px; padding: 16px 20px;">
                <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" style="display: flex; flex-wrap: wrap; gap: 14px; align-items: flex-end;">
                    <input type="hidden" name="page" value="lead-intelligence-google">
                    <input type="hidden" name="periodo" value="<?php echo esc_attr($periodo); ?>">
                    <?php if ($is_period_fixed): ?>
                        <input type="hidden" name="li_explicit_period" value="1">
                    <?php endif; ?>

                    <!-- Seletor de Período -->
                    <div>
                        <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #64748b; margin-bottom: 6px;">Período</label>
                        <div style="display: inline-flex; background: #f1f5f9; padding: 3px; border-radius: 6px; border: 1px solid #cbd5e1;">
                            <?php 
                            $periods = [
                                'today'     => 'Hoje',
                                'yesterday' => 'Ontem',
                                '7d'        => '7 Dias',
                                '30d'       => '30 Dias',
                                'month'     => 'Este Mês',
                                'all'       => 'Todo',
                                'custom'    => 'Personalizado'
                            ];
                            foreach ($periods as $k => $label): ?>
                                <a href="<?php echo esc_url(add_query_arg(['periodo' => $k, 's' => $search_term, 'status' => $filter_status, 'utm' => $filter_utm, 'li_explicit_period' => 1], remove_query_arg(['from', 'to']))); ?>" 
                                   class="button-link" 
                                   style="padding: 4px 10px; font-size: 12px; font-weight: 600; text-decoration: none; border-radius: 4px; <?php echo $periodo === $k ? 'background: #0073aa; color: #fff;' : 'color: #334155;'; ?>">
                                    <?php echo esc_html($label); ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Datas Customizadas -->
                    <?php if ($periodo === 'custom'): ?>
                        <div style="display: flex; gap: 8px; align-items: center;">
                            <div>
                                <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #64748b; margin-bottom: 6px;">De</label>
                                <input type="date" name="from" value="<?php echo esc_attr($input_from); ?>" style="height: 32px; font-size: 13px;">
                            </div>
                            <div>
                                <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #64748b; margin-bottom: 6px;">Até</label>
                                <input type="date" name="to" value="<?php echo esc_attr($input_to); ?>" style="height: 32px; font-size: 13px;">
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Seletor de UTM -->
                    <div style="min-width: 210px;">
                        <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #64748b; margin-bottom: 6px;">Filtrar por UTM</label>
                        <select name="utm" onchange="this.form.submit()" style="width: 100%; height: 32px; font-size: 13px; border-radius: 4px;">
                            <option value="">Todas as UTMs (<?php echo number_format_i18n($total_period_all_utms); ?>)</option>
                            <?php
                            $selected_utm_in_list = ($filter_utm === '');
                            foreach ($utm_breakdown as $ub):
                                $ub_val = ($ub->utm_key === '') ? '__sem_utm__' : $ub->utm_key;
                                $ub_label = ($ub->utm_key === '') ? 'Sem UTM' : $ub->utm_key;
                                if ($filter_utm === $ub_val) {
                                    $selected_utm_in_list = true;
                                }
                            ?>
                                <option value="<?php echo esc_attr($ub_val); ?>" <?php selected($filter_utm, $ub_val); ?>>
                                    <?php echo esc_html($ub_label); ?> (<?php echo number_format_i18n((int) $ub->total); ?>)
                                </option>
                            <?php endforeach; ?>
                            <?php if (!$selected_utm_in_list): ?>
                                <option value="<?php echo esc_attr($filter_utm); ?>" selected="selected">
                                    <?php echo esc_html($filter_utm === '__sem_utm__' ? 'Sem UTM' : $filter_utm); ?> (0)
                                </option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <!-- Campo de Busca -->
                    <div style="flex: 1 1 200px;">
                        <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #64748b; margin-bottom: 6px;">Pesquisar</label>
                        <input type="text" name="s" value="<?php echo esc_attr($search_term); ?>" placeholder="Buscar por nome, telefone, Lead ID, UTM ou instância..." style="width: 100%; height: 32px; font-size: 13px;">
                    </div>

                    <!-- Botões -->
                    <div style="display: flex; gap: 8px;">
                        <button type="submit" class="button button-primary" style="height: 32px;">
                            🔍 Filtrar
                        </button>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=lead-intelligence-google')); ?>" class="button button-secondary" style="height: 32px; line-height: 30px;">
                            Limpar
                        </a>
                    </div>
                </form>

                <?php
                $base_utm_args = [
                    'page'               => 'lead-intelligence-google',
                    'periodo'            => $periodo,
                    's'                  => $search_term,
                    'status'             => $filter_status,
                    'li_explicit_period' => 1,
                ];
                if ($periodo === 'custom') {
                    $base_utm_args['from'] = $input_from;
                    $base_utm_args['to']   = $input_to;
                }
                ?>
                <?php if (!empty($utm_breakdown)): ?>
                    <div style="margin-top: 14px; padding-top: 12px; border-top: 1px solid #e2e8f0; display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                        <span style="font-size: 11px; font-weight: 700; text-transform: uppercase; color: #64748b; margin-right: 4px;">
                            📊 Leads por UTM:
                        </span>
                        <?php
                        $all_utm_url = add_query_arg(array_merge($base_utm_args, ['utm' => '']), admin_url('admin.php'));
                        ?>
                        <a href="<?php echo esc_url($all_utm_url); ?>"
                           style="display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; text-decoration: none; border: 1px solid <?php echo $filter_utm === '' ? '#0284c7' : '#cbd5e1'; ?>; background: <?php echo $filter_utm === '' ? '#0284c7' : '#f8fafc'; ?>; color: <?php echo $filter_utm === '' ? '#fff' : '#334155'; ?>;">
                            Todas
                            <span style="background: <?php echo $filter_utm === '' ? 'rgba(255,255,255,0.22)' : '#e2e8f0'; ?>; color: <?php echo $filter_utm === '' ? '#fff' : '#0f172a'; ?>; padding: 1px 6px; border-radius: 999px; font-size: 11px; font-weight: 700;">
                                <?php echo number_format_i18n($total_period_all_utms); ?>
                            </span>
                        </a>
                        <?php foreach ($utm_breakdown as $ub):
                            $ub_val   = ($ub->utm_key === '') ? '__sem_utm__' : $ub->utm_key;
                            $ub_label = ($ub->utm_key === '') ? 'Sem UTM' : $ub->utm_key;
                            $ub_count = (int) $ub->total;
                            $ub_pct   = $total_period_all_utms > 0 ? round(($ub_count / $total_period_all_utms) * 100, 1) : 0;
                            $is_active_utm = ($filter_utm === $ub_val);
                            $ub_url   = add_query_arg(array_merge($base_utm_args, ['utm' => $ub_val]), admin_url('admin.php'));
                        ?>
                            <a href="<?php echo esc_url($ub_url); ?>"
                               title="Filtrar leads da UTM <?php echo esc_attr($ub_label); ?> (<?php echo esc_attr($ub_count); ?> leads &bull; <?php echo esc_attr($ub_pct); ?>%)"
                               style="display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; text-decoration: none; border: 1px solid <?php echo $is_active_utm ? '#0369a1' : '#bae6fd'; ?>; background: <?php echo $is_active_utm ? '#0369a1' : '#f0f9ff'; ?>; color: <?php echo $is_active_utm ? '#fff' : '#0369a1'; ?>;">
                                <span><?php echo esc_html($ub_label); ?></span>
                                <span style="background: <?php echo $is_active_utm ? 'rgba(255,255,255,0.22)' : '#e0f2fe'; ?>; color: <?php echo $is_active_utm ? '#fff' : '#0c4a6e'; ?>; padding: 1px 6px; border-radius: 999px; font-size: 11px; font-weight: 700;">
                                    <?php echo number_format_i18n($ub_count); ?> (<?php echo esc_html($ub_pct); ?>%)
                                </span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($campanhas_custos)): ?>
                <!-- TABELA DE GASTOS POR CAMPANHA GOOGLE ADS API -->
                <div class="li-card" style="padding: 0; overflow-x: auto; margin-bottom: 20px;">
                    <div style="padding: 14px 20px; border-bottom: 1px solid #e2e8f0; background: #f8fafc; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                        <div>
                            <h3 style="margin: 0; font-size: 15px; font-weight: 700; color: #1e293b;">
                                📊 Investimento e Performance por Campanha (Google Ads API)
                            </h3>
                            <p style="margin: 2px 0 0; font-size: 12px; color: #64748b;">
                                Dados oficiais de gastos, cliques e impressões sincronizados diretamente da sua conta Google Ads.
                            </p>
                        </div>
                        <span class="li-badge" style="background: #e0f2fe; color: #0369a1; font-weight: 700;">
                            <?php echo count($campanhas_custos); ?> campanhas ativas
                        </span>
                    </div>

                    <table class="wp-list-table widefat fixed striped li-table">
                        <thead>
                            <tr>
                                <th>Campanha Google Ads</th>
                                <th style="width: 140px; text-align: right;">Investimento (R$)</th>
                                <th style="width: 110px; text-align: center;">Cliques</th>
                                <th style="width: 110px; text-align: center;">Impressões</th>
                                <th style="width: 100px; text-align: center;">CTR</th>
                                <th style="width: 110px; text-align: center;">CPC Médio</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($campanhas_custos as $c_cost): 
                                $c_ctr = $c_cost->total_impressions > 0 ? round(($c_cost->total_clicks / $c_cost->total_impressions) * 100, 2) : 0;
                                $c_cpc = $c_cost->total_clicks > 0 ? round($c_cost->total_cost / $c_cost->total_clicks, 2) : 0;
                            ?>
                                <tr>
                                    <td>
                                        <strong><?php echo esc_html($c_cost->campaign_name ?: 'ID: ' . $c_cost->campaign_id); ?></strong>
                                    </td>
                                    <td style="text-align: right; font-weight: 700; color: #0369a1;">
                                        R$ <?php echo number_format($c_cost->total_cost, 2, ',', '.'); ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <?php echo number_format_i18n($c_cost->total_clicks); ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <?php echo number_format_i18n($c_cost->total_impressions); ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <?php echo esc_html($c_ctr); ?>%
                                    </td>
                                    <td style="text-align: center;">
                                        R$ <?php echo number_format($c_cpc, 2, ',', '.'); ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <!-- TABELA DE LEADS GOOGLE ADS (ESTILO NATIVO WORDPRESS) -->
            <div class="li-card" style="padding: 0; overflow-x: auto;">
                <div style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                    <div>
                        <h3 class="li-card-title" style="margin: 0; font-size: 16px;">Leads Capturados via Google Ads</h3>
                        <p class="li-card-desc" style="margin: 2px 0 0; font-size: 12px;">Contatos identificados com origem de Rede de Pesquisa, Display ou campanhas Google.</p>
                    </div>
                    <span class="li-badge" style="background: rgba(66, 133, 244, 0.15); color: #1a73e8; font-weight: 700;">
                        <?php
                        if ($total_filtered > count($leads)) {
                            echo esc_html('Exibindo ' . number_format_i18n(count($leads)) . ' de ' . number_format_i18n($total_filtered) . ' leads');
                        } else {
                            echo esc_html(number_format_i18n($total_filtered) . ' leads exibidos');
                        }
                        ?>
                    </span>
                </div>

                <table class="wp-list-table widefat fixed striped li-table">
                    <thead>
                        <tr>
                            <th style="width: 55px;">ID</th>
                            <th style="width: 100px;">Lead ID</th>
                            <th style="width: 110px;">Data</th>
                            <th>Nome / Lead</th>
                            <th style="width: 150px;">Telefone / WhatsApp</th>
                            <th style="width: 135px;">Instância</th>
                            <th>Curso / Interesse</th>
                            <th style="width: 160px;">UTM</th>
                            <th style="width: 140px; text-align: center;">Etapa do Funil</th>
                            <th style="width: 110px; text-align: center;">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($leads)): ?>
                            <tr>
                                <td colspan="10" style="text-align: center; padding: 35px; color: #64748b;">
                                    Nenhum lead Google Ads encontrado no período selecionado.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($leads as $lead): 
                                $lead_phone_clean = preg_replace('/\D/', '', $lead->telefone_normalizado ?: ($lead->telefone ?? ''));
                                $etapa_raw = !empty($lead->etapa_funil) && strcasecmp(trim($lead->etapa_funil), 'pendente') !== 0
                                    ? trim($lead->etapa_funil)
                                    : ($lead->qualificacao_status === 'qualificado' ? 'Matrícula Realizada' : ($lead->qualificacao_status === 'nao_qualificado' ? 'Desqualificado' : 'Formulário Enviado'));

                                // Estilização visual inteligente da Etapa do Funil baseada em termos comerciais reais
                                $etapa_lower = mb_strtolower($etapa_raw, 'UTF-8');
                                if (preg_match('/(venda|vendid|matricul|aluno|fechado|ganho|pago|aprovad)/iu', $etapa_lower)) {
                                    $etapa_badge_style = 'background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0;';
                                    $etapa_icon = '🎓';
                                } elseif (preg_match('/(desqualificad|nao[ _-]?convertid|não[ _-]?convertid|perda|perdido|cancelad|recusad|invalido|inválido|sem[ _-]?perfil|descarte)/iu', $etapa_lower)) {
                                    $etapa_badge_style = 'background: #ffe4e6; color: #be123c; border: 1px solid #fecdd3;';
                                    $etapa_icon = '❌';
                                } elseif (preg_match('/(tentativa|contato|atendimento|aguardando)/iu', $etapa_lower)) {
                                    $etapa_badge_style = 'background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd;';
                                    $etapa_icon = '📞';
                                } elseif (preg_match('/(negocia|proposta|analis|boleto|remarketing)/iu', $etapa_lower)) {
                                    $etapa_badge_style = 'background: #fef3c7; color: #b45309; border: 1px solid #fde68a;';
                                    $etapa_icon = '⏳';
                                } else {
                                    $etapa_badge_style = 'background: #f1f5f9; color: #475569; border: 1px solid #e2e8f0;';
                                    $etapa_icon = '📝';
                                }
                                
                                // Extrai apenas a utm_source de forma limpa
                                $source_display = $lead->utm_source;
                                if (empty($source_display) && !empty($lead->pagina_origem) && strpos($lead->pagina_origem, 'utm_source=') !== false) {
                                    $parsed_q = parse_url($lead->pagina_origem, PHP_URL_QUERY);
                                    if (!empty($parsed_q)) {
                                        parse_str($parsed_q, $q_params);
                                        if (!empty($q_params['utm_source'])) {
                                            $source_display = sanitize_text_field($q_params['utm_source']);
                                        }
                                    }
                                }
                            ?>
                                <tr>
                                    <td><strong>#<?php echo esc_html($lead->id); ?></strong></td>
                                    <td>
                                        <?php if (!empty($lead->leadid)): ?>
                                            <code style="background: #f8fafc; color: #334155; border: 1px solid #cbd5e1; font-weight: 700; font-size: 11px; padding: 2px 6px; border-radius: 4px; display: inline-block; max-width: 88px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: middle;" title="Lead ID: <?php echo esc_attr($lead->leadid); ?>">
                                                #<?php echo esc_html($lead->leadid); ?>
                                            </code>
                                        <?php else: ?>
                                            <span style="color: #cbd5e1; font-size: 12px;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-size: 12px; font-weight: 600;"><?php echo esc_html(date_i18n('d/m/Y', strtotime($lead->data_cadastro))); ?></div>
                                        <div style="font-size: 11px; color: #64748b;"><?php echo esc_html(date_i18n('H:i', strtotime($lead->data_cadastro))); ?></div>
                                    </td>
                                    <td>
                                        <strong><?php echo !empty($lead->nome) ? esc_html($lead->nome) : '<span style="color:#94a3b8">Sem nome</span>'; ?></strong>
                                        <?php if (!empty($lead->email)): ?>
                                            <div style="font-size: 11px; color: #64748b;"><?php echo esc_html($lead->email); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($lead_phone_clean)): ?>
                                            <a href="https://wa.me/<?php echo esc_attr($lead_phone_clean); ?>" target="_blank" style="color: #059669; font-weight: 600; text-decoration: none;">
                                                💬 <?php echo esc_html(PhoneNormalizer::format_display($lead->telefone ?: $lead->telefone_normalizado)); ?>
                                            </a>
                                        <?php else: ?>
                                            <span style="color: #94a3b8;">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php 
                                        $inst_val = !empty($lead->instancia) ? $lead->instancia : (!empty($lead->polo) ? $lead->polo : '');
                                        ?>
                                        <?php if (!empty($inst_val)): ?>
                                            <span class="li-badge" style="background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; font-weight: 600; font-size: 11px; padding: 2px 7px; border-radius: 4px; display: inline-flex; align-items: center; gap: 4px; text-transform: capitalize;" title="Instância: <?php echo esc_attr($inst_val); ?>">
                                                <span>🏛️</span> <?php echo esc_html($inst_val); ?>
                                            </span>
                                        <?php else: ?>
                                            <span style="color: #cbd5e1; font-size: 12px;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span style="font-size: 12px; color: #334155;"><?php echo esc_html($lead->tipo_curso ?: ($lead->area_interesse ?: '-')); ?></span>
                                    </td>
                                    <td>
                                        <?php if (!empty($source_display)): ?>
                                            <a href="<?php echo esc_url(add_query_arg(array_merge($base_utm_args, ['utm' => $source_display]), admin_url('admin.php'))); ?>" title="Clique para filtrar por esta UTM" style="text-decoration: none;">
                                                <code style="background: #e0f2fe; color: #0369a1; padding: 3px 7px; border-radius: 4px; font-size: 11px; font-weight: 600; display: inline-block; cursor: pointer;">
                                                    <?php echo esc_html($source_display); ?>
                                                </code>
                                            </a>
                                        <?php else: ?>
                                            <a href="<?php echo esc_url(add_query_arg(array_merge($base_utm_args, ['utm' => '__sem_utm__']), admin_url('admin.php'))); ?>" title="Clique para filtrar leads sem UTM" style="color: #94a3b8; font-size: 11px; font-style: italic; text-decoration: none;">Sem UTM</a>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <span class="li-badge" style="display: inline-flex; align-items: center; gap: 4px; font-size: 11px; font-weight: 600; padding: 3px 8px; border-radius: 4px; <?php echo esc_attr($etapa_badge_style); ?>">
                                            <span><?php echo esc_html($etapa_icon); ?></span>
                                            <span><?php echo esc_html($etapa_raw); ?></span>
                                        </span>
                                    </td>
                                    <td style="text-align: center;">
                                        <span class="li-badge <?php echo $lead->qualificacao_status === 'qualificado' ? 'li-status-qualificado' : ($lead->qualificacao_status === 'nao_qualificado' ? 'li-status-desqualificado' : 'li-status-cinza'); ?>" style="font-weight: 600;">
                                            <?php 
                                            if ($lead->qualificacao_status === 'qualificado') {
                                                echo 'Venda';
                                            } elseif ($lead->qualificacao_status === 'nao_qualificado') {
                                                echo 'Não Qualificado';
                                            } else {
                                                echo 'Pendente';
                                            }
                                            ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
    }
}
