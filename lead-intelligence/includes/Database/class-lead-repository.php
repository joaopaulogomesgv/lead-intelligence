<?php
namespace LeadIntelligence\Database;

use LeadIntelligence\PhoneNormalizer;
use LeadIntelligence\Logger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Repositório de Acesso a Dados e Operações de Leads
 */
class LeadRepository {

    /**
     * Localiza lead por telefone considerando variações de 9º dígito e DDI
     *
     * @param string $phone
     * @return object|null
     */
    public static function find_by_phone($phone) {
        global $wpdb;
        $variations = PhoneNormalizer::get_lookup_variations($phone);
        if (empty($variations)) {
            return null;
        }

        $table = DbSchema::get_leads_table();
        $placeholders = implode(',', array_fill(0, count($variations), '%s'));

        // Query ultrarrápida: aproveita os índices de telefone_normalizado e telefone (tempo < 0.1ms)
        $query = $wpdb->prepare(
            "SELECT * FROM {$table} 
             WHERE telefone_normalizado IN ({$placeholders}) 
                OR telefone IN ({$placeholders}) 
             ORDER BY id DESC LIMIT 1",
            array_merge($variations, $variations)
        );

        $row = $wpdb->get_row($query);

        // Auto-cura em memória: garante telefone_normalizado disponível
        if ($row && empty($row->telefone_normalizado)) {
            $row->telefone_normalizado = PhoneNormalizer::normalize($row->telefone ?: $phone);
        }

        return $row;
    }

    /**
     * Localiza lead por e-mail (tolerante a maiúsculas e espaços com índice)
     *
     * @param string $email
     * @return object|null
     */
    public static function find_by_email($email) {
        global $wpdb;
        $clean_email = strtolower(trim((string) $email));
        if (empty($clean_email)) {
            return null;
        }

        $table = DbSchema::get_leads_table();
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE email = %s OR email = %s ORDER BY id DESC LIMIT 1",
            $clean_email,
            (string) $email
        ));
    }

    /**
     * Localiza lead por ID
     *
     * @param int $id
     * @return object|null
     */
    public static function find_by_id($id) {
        global $wpdb;
        $table = DbSchema::get_leads_table();
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
    }

    /**
     * Cria ou atualiza lead preservando dados anteriores e gravando histórico de auditoria
     *
     * @param array $data
     * @param string $origem 'elementor', 'spreadsheet', 'whatsapp', 'manual'
     * @return int ID do lead
     */
    public static function save_lead($data, $origem = 'elementor') {
        global $wpdb;
        $table = DbSchema::get_leads_table();
        $history_table = DbSchema::get_history_table();

        $telefone = isset($data['telefone']) ? sanitize_text_field($data['telefone']) : '';
        $tel_normalizado = !empty($telefone) ? PhoneNormalizer::normalize($telefone) : '';
        $email = isset($data['email']) ? sanitize_email($data['email']) : '';

        // Tenta encontrar lead existente: prioridade 1 = telefone, prioridade 2 = email
        $existing = null;
        if (!empty($tel_normalizado)) {
            $existing = self::find_by_phone($tel_normalizado);
        }
        if (!$existing && !empty($email)) {
            $existing = self::find_by_email($email);
        }

        $current_user_id = get_current_user_id();

        // Proteção contra ad_id preenchido erroneamente com o mesmo valor de leadid
        if (isset($data['ad_id'], $data['leadid']) && !empty($data['leadid']) && $data['ad_id'] === $data['leadid']) {
            $data['ad_id'] = '';
        }

        if ($existing) {
            $lead_id = (int) $existing->id;
            $update_fields = [];
            $history_entries = [];

            // Compara campos e atualiza apenas os pertinentes
            foreach ($data as $key => $val) {
                // Não altera id, uuid ou created_at
                if (in_array($key, ['id', 'uuid', 'created_at', 'data_cadastro'])) {
                    continue;
                }

                $old_val = isset($existing->$key) ? (string) $existing->$key : '';
                $new_val = is_array($val) ? wp_json_encode($val) : (string) $val;

                // Se o valor novo não for vazio e for diferente do anterior
                if ($new_val !== '' && $new_val !== $old_val) {
                    $update_fields[$key] = $val;

                    // Registra no histórico se o campo antigo já continha valor
                    if ($old_val !== '') {
                        $history_entries[] = [
                            'lead_id'        => $lead_id,
                            'campo'          => $key,
                            'valor_anterior' => $old_val,
                            'valor_novo'     => $new_val,
                            'origem'         => $origem,
                            'usuario_id'     => $current_user_id,
                            'created_at'     => current_time('mysql'),
                        ];
                    }
                }
            }

            // Sempre garante telefone normalizado se fornecido
            if (!empty($tel_normalizado) && empty($existing->telefone_normalizado)) {
                $update_fields['telefone_normalizado'] = $tel_normalizado;
            }

            // Preservação de ciclo longo (First Touch & Lead Time)
            if ($origem === 'elementor') {
                if (empty($existing->utm_source_first)) {
                    $update_fields['utm_source_first'] = !empty($data['utm_source']) ? $data['utm_source'] : (!empty($existing->utm_source) ? $existing->utm_source : '');
                }
                if (empty($existing->data_primeira_captura)) {
                    $update_fields['data_primeira_captura'] = !empty($existing->data_cadastro) ? $existing->data_cadastro : current_time('mysql');
                }
                if (!empty($existing->qualificacao_data)) {
                    $t_first = strtotime($update_fields['data_primeira_captura'] ?? $existing->data_cadastro);
                    $t_qual  = strtotime($existing->qualificacao_data);
                    if ($t_qual >= $t_first) {
                        $update_fields['dias_para_conversao'] = (int) floor(($t_qual - $t_first) / 86400);
                    }
                }
            }

            if (!empty($update_fields)) {
                $update_fields['updated_at'] = current_time('mysql');
                $wpdb->update($table, $update_fields, ['id' => $lead_id]);

                // Salva histórico de auditoria
                foreach ($history_entries as $entry) {
                    $wpdb->insert($history_table, $entry);
                }
            }

            Logger::debug('Leads', "Lead existente #{$lead_id} atualizado via {$origem}.", [
                'telefone' => $tel_normalizado,
                'email'    => $email,
                'campos'   => array_keys($update_fields),
            ]);

            return $lead_id;
        }

        // Novo Lead
        $uuid = wp_generate_uuid4();
        $insert_data = array_merge([
            'uuid'                 => $uuid,
            'telefone_normalizado' => $tel_normalizado,
            'qualificacao_status'  => 'pendente',
            'data_cadastro'        => current_time('mysql'),
            'created_at'           => current_time('mysql'),
            'updated_at'           => current_time('mysql'),
        ], $data);

        // Se telefone normalizado foi calculado, assegura consistência
        if (!empty($tel_normalizado)) {
            $insert_data['telefone_normalizado'] = $tel_normalizado;
        }

        // Garante limites seguros de colunas varchar (ex: lead_id longo do Google Ads Lead Form)
        if (!empty($insert_data['leadid']) && strlen((string) $insert_data['leadid']) > 250) {
            $insert_data['leadid'] = substr((string) $insert_data['leadid'], 0, 250);
        }

        $inserted = $wpdb->insert($table, $insert_data);
        $lead_id = (int) $wpdb->insert_id;

        if ($inserted === false || $lead_id <= 0) {
            Logger::error('Leads', "Falha ao inserir novo lead no banco via {$origem}: " . ($wpdb->last_error ?: 'erro desconhecido'), [
                'nome'     => isset($data['nome']) ? $data['nome'] : '',
                'telefone' => $tel_normalizado,
                'email'    => $email,
                'leadid'   => isset($insert_data['leadid']) ? substr((string) $insert_data['leadid'], 0, 120) : '',
            ]);
            return 0;
        }

        // Histórico de criação inicial
        $wpdb->insert($history_table, [
            'lead_id'        => $lead_id,
            'campo'          => 'criacao',
            'valor_anterior' => '',
            'valor_novo'     => "Lead criado via {$origem}",
            'origem'         => $origem,
            'usuario_id'     => $current_user_id,
            'created_at'     => current_time('mysql'),
        ]);

        Logger::info('Leads', "Novo lead #{$lead_id} cadastrado com sucesso via {$origem}.", [
            'nome'     => isset($data['nome']) ? $data['nome'] : '',
            'telefone' => $tel_normalizado,
            'email'    => $email,
        ]);

        return $lead_id;
    }

    /**
     * Busca leads com paginação e filtros
     */
    public static function get_leads($args = []) {
        global $wpdb;
        $table = DbSchema::get_leads_table();

        $defaults = [
            'page'         => 1,
            'per_page'     => 20,
            'search'       => '',
            'status'       => '',
            'campaign'     => '',
            'utm_source'   => '',
            'orderby'      => 'id',
            'order'        => 'DESC',
            'date_from'    => '',
            'date_to'      => '',
        ];

        $args = wp_parse_args($args, $defaults);
        $where = ['1=1'];
        $params = [];

        if (!empty($args['search'])) {
            $raw_search = trim($args['search']);
            $search = '%' . $wpdb->esc_like($raw_search) . '%';
            $clean_id = (int) ltrim($raw_search, '#');
            $digits_only = preg_replace('/\D/', '', $raw_search);

            $search_conds = [
                "nome LIKE %s",
                "email LIKE %s",
                "telefone LIKE %s",
                "telefone_normalizado LIKE %s",
                "area_interesse LIKE %s",
                "utm_source LIKE %s",
                "utm_campaign LIKE %s",
                "pagina_origem LIKE %s",
                "instancia LIKE %s",
                "leadid LIKE %s",
                "polo LIKE %s"
            ];
            $search_params = array_fill(0, count($search_conds), $search);

            if ($clean_id > 0) {
                array_unshift($search_conds, "id = %d");
                array_unshift($search_params, $clean_id);
            }

            if (!empty($digits_only) && strlen($digits_only) >= 8) {
                $search_conds[] = "telefone_normalizado LIKE %s";
                $search_params[] = '%' . $wpdb->esc_like($digits_only) . '%';
            }

            $where[] = "(" . implode(' OR ', $search_conds) . ")";
            $params = array_merge($params, $search_params);
        }

        if (!empty($args['utm_source'])) {
            $src_val = trim($args['utm_source']);
            $src_like = '%' . $wpdb->esc_like($src_val) . '%';
            $where[] = "(utm_source = %s OR utm_source_first = %s OR utm_source LIKE %s OR pagina_origem LIKE %s)";
            $params[] = $src_val;
            $params[] = $src_val;
            $params[] = $src_like;
            $params[] = '%' . $wpdb->esc_like('utm_source=' . $src_val) . '%';
        }

        if (!empty($args['instancia'])) {
            $inst_val = trim($args['instancia']);
            if ($inst_val === 'none' || $inst_val === 'sem_instancia') {
                $where[] = "((instancia IS NULL OR TRIM(instancia) = '') AND (polo IS NULL OR TRIM(polo) = ''))";
            } else {
                $where[] = "(instancia = %s OR polo = %s)";
                $params[] = $inst_val;
                $params[] = $inst_val;
            }
        }

        if (!empty($args['status'])) {
            $where[] = "qualificacao_status = %s";
            $params[] = $args['status'];
        }

        if (!empty($args['campaign'])) {
            $where[] = "utm_campaign = %s";
            $params[] = $args['campaign'];
        }

        if (!empty($args['date_from'])) {
            $where[] = "data_cadastro >= %s";
            $params[] = $args['date_from'] . ' 00:00:00';
        }

        if (!empty($args['date_to'])) {
            $where[] = "data_cadastro <= %s";
            $params[] = $args['date_to'] . ' 23:59:59';
        }

        if (!empty($args['channel'])) {
            $chan = sanitize_key($args['channel']);
            $chan_sql = self::get_channel_sql_condition($chan);
            if (!empty($chan_sql)) {
                $where[] = $chan_sql;
            }
        }

        $where_sql = implode(' AND ', $where);

        $allowed_orderby = ['id', 'nome', 'email', 'data_cadastro', 'qualificacao_status', 'score'];
        $orderby = in_array($args['orderby'], $allowed_orderby) ? $args['orderby'] : 'id';
        $order = strtoupper($args['order']) === 'ASC' ? 'ASC' : 'DESC';

        $offset = ($args['page'] - 1) * $args['per_page'];

        // Total de registros
        $count_query = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
        if (!empty($params)) {
            $count_query = $wpdb->prepare($count_query, $params);
        }
        $total = (int) $wpdb->get_var($count_query);

        // Dados
        $data_query = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
        $data_params = array_merge($params, [$args['per_page'], $offset]);
        $items = $wpdb->get_results($wpdb->prepare($data_query, $data_params));

        return [
            'items'       => $items,
            'total'       => $total,
            'pages'       => ceil($total / $args['per_page']),
            'page'        => $args['page'],
            'per_page'    => $args['per_page'],
        ];
    }

    /**
     * Retorna a expressão SQL unificada e segura para classificar leads por canal
     *
     * @param string $channel 'google_ads' | 'meta_ads' | 'whatsapp' | 'organico'
     * @return string Cláusula SQL para WHERE ou CASE WHEN
     */
    public static function get_channel_sql_condition($channel) {
        $chan = sanitize_key($channel);

        // Condição para leads cuja origem cadastral é estritamente uma planilha (não inclui leads reais de WhatsApp Cloud com phone_number_id)
        $planilha_condition = "(
            (phone_number_id IS NULL OR TRIM(phone_number_id) = '') AND (
                (formulario_nome IS NOT NULL AND INSTR(LOWER(formulario_nome), 'planilha') > 0) OR
                (pagina_origem IS NOT NULL AND INSTR(LOWER(pagina_origem), 'planilha:') > 0) OR
                (utm_source IS NOT NULL AND (LOWER(utm_source) IN ('planilha', 'planilha_google', 'planilha_meta', 'planilha_upload', 'planilha_sheets') OR INSTR(LOWER(utm_source), 'planilha') > 0)) OR
                (qualificacao_origem IS NOT NULL AND INSTR(LOWER(qualificacao_origem), 'planilha:') > 0 AND (formulario_id IS NULL OR formulario_id = '' OR LOWER(formulario_id) LIKE '%planilha%')) OR
                (motivo_qualificacao IS NOT NULL AND INSTR(LOWER(motivo_qualificacao), 'planilha') > 0 AND (formulario_id IS NULL OR formulario_id = ''))
            )
        )";

        if ($chan === 'planilha') {
            return $planilha_condition;
        }

        if ($chan === 'planilha_google') {
            return "({$planilha_condition} AND (INSTR(LOWER(COALESCE(formulario_nome, '')), 'google') > 0 OR INSTR(LOWER(COALESCE(utm_source, '')), 'google') > 0))";
        }

        if ($chan === 'planilha_meta') {
            return "({$planilha_condition} AND (INSTR(LOWER(COALESCE(formulario_nome, '')), 'meta') > 0 OR INSTR(LOWER(COALESCE(formulario_nome, '')), 'facebook') > 0 OR INSTR(LOWER(COALESCE(formulario_nome, '')), 'instagram') > 0 OR INSTR(LOWER(COALESCE(utm_source, '')), 'meta') > 0 OR INSTR(LOWER(COALESCE(utm_source, '')), 'facebook') > 0 OR INSTR(LOWER(COALESCE(utm_source, '')), 'instagram') > 0 OR (fbclid IS NOT NULL AND TRIM(fbclid) != '')))";
        }

        // Condição para leads vindos da Extensão Nativa de Formulário do Google Ads ou Campanhas de Formulário Google (Google Lead Form)
        $google_lead_form_condition = "(
            LOWER(COALESCE(utm_source, '')) IN ('google_lead_form', 'google-lead-form', 'lead_form') OR
            INSTR(LOWER(COALESCE(utm_source, '')), 'lead_form') > 0 OR
            LOWER(COALESCE(utm_medium, '')) IN ('lead_form', 'leadform', 'lead-form') OR
            INSTR(LOWER(COALESCE(formulario_nome, '')), 'lead form') > 0 OR
            INSTR(LOWER(COALESCE(formulario_nome, '')), 'leadform') > 0 OR
            INSTR(LOWER(COALESCE(formulario_nome, '')), 'formulario google') > 0 OR
            INSTR(LOWER(COALESCE(formulario_nome, '')), 'formulário google') > 0 OR
            INSTR(LOWER(COALESCE(formulario_nome, '')), 'formulario do google') > 0 OR
            INSTR(LOWER(COALESCE(formulario_nome, '')), 'formulário do google') > 0 OR
            INSTR(LOWER(COALESCE(formulario_nome, '')), 'google lead form') > 0 OR
            INSTR(LOWER(COALESCE(formulario_nome, '')), 'google form') > 0 OR
            INSTR(LOWER(COALESCE(pagina_origem, '')), 'lead form') > 0 OR
            INSTR(LOWER(COALESCE(pagina_origem, '')), 'formulario google') > 0 OR
            INSTR(LOWER(COALESCE(pagina_origem, '')), 'formulário google') > 0 OR
            INSTR(LOWER(COALESCE(pagina_origem, '')), 'google_lead_form') > 0 OR
            INSTR(LOWER(COALESCE(pagina_origem, '')), 'google form') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'formulario google') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'formulário google') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'formulario_google') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'formulario-google') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'formulario do google') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'formulário do google') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'google_lead_form') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'google-lead-form') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'lead_form') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'lead form') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'leadform') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'form google') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'form_google') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'google form') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'formulario google') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'formulário google') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'formulario_google') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'formulario-google') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'formulario do google') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'formulário do google') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'google_lead_form') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'google-lead-form') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'lead_form') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'lead form') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'leadform') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'form google') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'form_google') > 0 OR
            INSTR(LOWER(COALESCE(campaign_name, '')), 'google form') > 0
        )";

        if ($chan === 'google_lead_form' || $chan === 'lead_form') {
            return $google_lead_form_condition;
        }

        $whatsapp_condition = "(
            (formulario_nome IS NOT NULL AND INSTR(LOWER(formulario_nome), 'whatsapp') > 0) OR
            (whatsapp_status IS NOT NULL AND TRIM(whatsapp_status) != '') OR
            (conversation_id IS NOT NULL AND TRIM(conversation_id) != '') OR
            (pagina_origem IS NOT NULL AND INSTR(LOWER(pagina_origem), 'whatsapp') > 0) OR
            (qualificacao_origem IS NOT NULL AND INSTR(LOWER(qualificacao_origem), 'whatsapp') > 0)
        )";

        $google_raw = "(
            (gclid IS NOT NULL AND TRIM(gclid) != '') OR
            (gad_source IS NOT NULL AND TRIM(gad_source) != '') OR
            (gbraid IS NOT NULL AND TRIM(gbraid) != '') OR
            (wbraid IS NOT NULL AND TRIM(wbraid) != '') OR
            (utm_source IS NOT NULL AND TRIM(utm_source) != '' AND LOWER(utm_source) NOT IN ('organico', 'direto', 'site', 'direct', 'referral', 'none')) OR
            LOWER(COALESCE(utm_source, '')) IN ('google', 'google_ads', 'google-ads', 'gads', 'adwords', 'googleads', 'google_cpc', 'google_search') OR
            INSTR(LOWER(COALESCE(utm_source, '')), 'google') > 0 OR
            INSTR(LOWER(COALESCE(utm_source, '')), 'gads') > 0 OR
            INSTR(LOWER(COALESCE(utm_source, '')), 'clique') > 0 OR
            INSTR(LOWER(COALESCE(utm_source, '')), 'aba-') > 0 OR
            INSTR(LOWER(COALESCE(utm_source, '')), 'search') > 0 OR
            INSTR(LOWER(COALESCE(utm_source, '')), 'pesquisa') > 0 OR
            INSTR(LOWER(COALESCE(utm_source, '')), 'pmax') > 0 OR
            INSTR(LOWER(COALESCE(utm_medium, '')), 'google') > 0 OR
            LOWER(COALESCE(utm_medium, '')) IN ('cpc', 'ppc', 'search', 'pmax', 'display') OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'google') > 0 OR
            INSTR(LOWER(COALESCE(utm_campaign, '')), 'gads') > 0 OR
            INSTR(LOWER(COALESCE(formulario_nome, '')), 'google') > 0 OR
            INSTR(LOWER(COALESCE(pagina_origem, '')), 'gclid=') > 0 OR
            INSTR(LOWER(COALESCE(pagina_origem, '')), 'gbraid=') > 0 OR
            INSTR(LOWER(COALESCE(pagina_origem, '')), 'wbraid=') > 0 OR
            INSTR(LOWER(COALESCE(pagina_origem, '')), 'gad_source=') > 0 OR
            INSTR(LOWER(COALESCE(pagina_origem, '')), 'gad_campaignid=') > 0 OR
            INSTR(LOWER(COALESCE(pagina_origem, '')), 'utm_source=google') > 0 OR
            INSTR(LOWER(COALESCE(pagina_origem, '')), 'utm_source=institucional-clique') > 0 OR
            INSTR(LOWER(COALESCE(referrer, '')), 'google.') > 0
        )";

        $google_condition = "({$google_raw} AND NOT {$whatsapp_condition} AND NOT {$planilha_condition} AND NOT {$google_lead_form_condition})";

        if ($chan === 'google_ads') {
            return $google_condition;
        }

        if ($chan === 'meta_ads') {
            $meta_raw = "(
                (ad_id IS NOT NULL AND TRIM(ad_id) != '' AND (leadid IS NULL OR leadid = '' OR ad_id != leadid) AND LENGTH(TRIM(ad_id)) >= 7) OR
                (fbclid IS NOT NULL AND TRIM(fbclid) != '') OR
                (conversation_id IS NOT NULL AND TRIM(conversation_id) != '') OR
                (formulario_nome IS NOT NULL AND INSTR(LOWER(formulario_nome), 'whatsapp') > 0) OR
                (whatsapp_status IS NOT NULL AND TRIM(whatsapp_status) != '') OR
                LOWER(COALESCE(utm_source, '')) IN ('meta', 'facebook', 'instagram', 'fb', 'ig', 'meta_ads', 'facebook_ads', 'instagram_feed', 'stories', 'reels') OR
                INSTR(LOWER(COALESCE(utm_source, '')), 'meta') > 0 OR
                INSTR(LOWER(COALESCE(utm_source, '')), 'facebook') > 0 OR
                INSTR(LOWER(COALESCE(utm_source, '')), 'instagram') > 0 OR
                INSTR(LOWER(COALESCE(utm_campaign, '')), 'meta') > 0 OR
                INSTR(LOWER(COALESCE(utm_campaign, '')), 'facebook') > 0 OR
                INSTR(LOWER(COALESCE(utm_campaign, '')), 'instagram') > 0
            )";
            // No modelo da empresa, Meta Ads é exclusivamente WhatsApp (Click-to-WhatsApp)
            return "({$whatsapp_condition} AND {$meta_raw} AND NOT {$planilha_condition})";
        }

        if ($chan === 'chatgpt' || $chan === 'chatgpt_ads') {
            return "(
                LOWER(COALESCE(utm_source, '')) IN ('chat-ads', 'chatgpt', 'chatgpt_ads', 'chat-gpt', 'openai', 'chat_ads') OR
                INSTR(LOWER(COALESCE(utm_source, '')), 'chat-ads') > 0 OR
                INSTR(LOWER(COALESCE(utm_source, '')), 'chatgpt') > 0 OR
                INSTR(LOWER(COALESCE(utm_source, '')), 'chat-gpt') > 0 OR
                INSTR(LOWER(COALESCE(utm_campaign, '')), 'chatgpt') > 0 OR
                INSTR(LOWER(COALESCE(utm_campaign, '')), 'chat-gpt') > 0 OR
                INSTR(LOWER(COALESCE(formulario_nome, '')), 'chat ads') > 0 OR
                INSTR(LOWER(COALESCE(formulario_nome, '')), 'chat-ads') > 0 OR
                INSTR(LOWER(COALESCE(formulario_nome, '')), 'chatgpt') > 0 OR
                INSTR(LOWER(COALESCE(pagina_origem, '')), 'chat-gpt') > 0 OR
                INSTR(LOWER(COALESCE(pagina_origem, '')), 'chatgpt') > 0 OR
                INSTR(LOWER(COALESCE(pagina_origem, '')), 'utm_source=chat-ads') > 0 OR
                INSTR(LOWER(COALESCE(referrer, '')), 'chatgpt.com') > 0 OR
                INSTR(LOWER(COALESCE(referrer, '')), 'openai.com') > 0
            )";
        }

        if ($chan === 'whatsapp') {
            return "({$whatsapp_condition} AND NOT {$planilha_condition})";
        }

        if ($chan === 'organico') {
            $google    = self::get_channel_sql_condition('google_ads');
            $meta      = self::get_channel_sql_condition('meta_ads');
            $wa        = self::get_channel_sql_condition('whatsapp');
            $chatgpt   = self::get_channel_sql_condition('chatgpt');
            $lead_form = self::get_channel_sql_condition('google_lead_form');
            return "(NOT ({$google}) AND NOT ({$meta}) AND NOT ({$wa}) AND NOT ({$chatgpt}) AND NOT ({$planilha_condition}) AND NOT ({$lead_form}))";
        }

        return '';
    }

    /**
     * Identifica o canal de tráfego/origem de um lead
     *
     * @param object $lead Objeto com colunas do lead
     * @return string 'google_ads' | 'google_lead_form' | 'meta_ads' | 'whatsapp' | 'chatgpt' | 'planilha' | 'planilha_google' | 'planilha_meta' | 'organico'
     */
    /**
     * Resolve o curso ou área de interesse real do lead, evitando que a Instância/Polo
     * seja exibida erroneamente na coluna de Curso.
     *
     * @param object|array $lead
     * @return string Nome do curso/área ou '—'
     */
    public static function resolve_course($lead) {
        if (!$lead) {
            return '—';
        }
        $lead = (object) $lead;

        $instancia  = strtolower(trim((string) ($lead->instancia ?? '')));
        $polo       = strtolower(trim((string) ($lead->polo ?? '')));
        $tipo_curso = trim((string) ($lead->tipo_curso ?? ''));
        $area       = trim((string) ($lead->area_interesse ?? ''));

        // Termos conhecidos de instâncias/polos que nunca devem ser exibidos como curso
        $known_instances = [
            'sao paulo', 'são paulo', 'sp', 'faveni', 'unifaveni', 'uniabeu',
            'cerquilho', 'vni', 'polo', 'instancia', 'instância', 'unidade',
            'campus', 'faculdade'
        ];

        $is_instance_value = function($val) use ($instancia, $polo, $known_instances) {
            if ($val === '') return true;
            $clean = strtolower(trim($val));
            if ($instancia !== '' && $clean === $instancia) return true;
            if ($polo !== '' && $clean === $polo) return true;
            if (in_array($clean, $known_instances, true)) return true;
            return false;
        };

        // 1. Se tipo_curso for válido e não for a instância
        if (!empty($tipo_curso) && !$is_instance_value($tipo_curso)) {
            return $tipo_curso;
        }

        // 2. Se area_interesse for válida e não for a instância
        if (!empty($area) && !$is_instance_value($area)) {
            return $area;
        }

        // 3. Tenta inferir da URL de origem da página
        if (!empty($lead->pagina_origem) && strpos($lead->pagina_origem, 'http') !== false) {
            $path = parse_url($lead->pagina_origem, PHP_URL_PATH);
            if (!empty($path)) {
                $segments = array_filter(explode('/', trim($path, '/')));
                $last_slug = end($segments);
                if (!empty($last_slug) && !in_array(strtolower($last_slug), $known_instances, true)) {
                    $formatted = str_replace(['-', '_'], ' ', $last_slug);
                    $formatted = preg_replace('/^(pos gradua[cç][aã]o em|pos gradua[cç][aã]o|curso de|gradua[cç][aã]o em)\s*/iu', '', $formatted);
                    if (mb_strlen($formatted) >= 3 && !preg_match('/^(home|contato|obrigado|landing|lp|formulario)/iu', $formatted)) {
                        return mb_convert_case(trim($formatted), MB_CASE_TITLE, 'UTF-8');
                    }
                }
            }
        }

        // 4. Tenta inferir de UTMs ou Campanha
        $utm_src  = strtolower(trim((string) ($lead->utm_source ?? '')));
        $utm_camp = strtolower(trim((string) ($lead->utm_campaign ?? '')));

        foreach ([$utm_camp, $utm_src] as $term) {
            if (empty($term)) continue;
            if (strpos($term, 'neuro') !== false) {
                return 'Neuropsicologia';
            } elseif (strpos($term, 'direito') !== false || strpos($term, 'jurid') !== false) {
                return 'Direito';
            } elseif (strpos($term, 'pedagog') !== false) {
                return 'Pedagogia';
            } elseif (strpos($term, 'psico') !== false) {
                return 'Psicologia';
            } elseif (strpos($term, 'letras') !== false) {
                return 'Letras';
            } elseif (strpos($term, 'gestao') !== false || strpos($term, 'gestão') !== false || strpos($term, 'adm') !== false) {
                return 'Gestão / Administração';
            } elseif (strpos($term, 'saude') !== false || strpos($term, 'saúde') !== false) {
                return 'Saúde';
            } elseif (strpos($term, 'engenharia') !== false) {
                return 'Engenharia';
            }
        }

        // 5. Tenta inferir do Nome do Formulário
        if (!empty($lead->formulario_nome)) {
            $fn = $lead->formulario_nome;
            if (!in_array(strtolower(trim($fn)), $known_instances, true) && !preg_match('/^(elementor|form[uú]l[aá]rio padro|form \d+|teste)/iu', $fn)) {
                return $fn;
            }
        }

        return '—';
    }

    public static function get_channel($lead) {
        if (!$lead) {
            return 'organico';
        }

        $utm_src  = strtolower(trim((string) ($lead->utm_source ?? '')));
        $utm_med  = strtolower(trim((string) ($lead->utm_medium ?? '')));
        $utm_camp = strtolower(trim((string) ($lead->utm_campaign ?? '')));
        $gclid    = trim((string) ($lead->gclid ?? ''));
        $gad_src  = trim((string) ($lead->gad_source ?? ''));
        $gbraid   = trim((string) ($lead->gbraid ?? ''));
        $wbraid   = trim((string) ($lead->wbraid ?? ''));
        $fbclid   = trim((string) ($lead->fbclid ?? ''));
        $fbc      = trim((string) ($lead->fbc ?? ''));
        $ad_id    = trim((string) ($lead->ad_id ?? ''));
        $adset_id = trim((string) ($lead->adset_id ?? ''));
        $form     = strtolower(trim((string) ($lead->formulario_nome ?? '')));
        $origem   = strtolower(trim((string) ($lead->pagina_origem ?? '')));
        $motivo   = strtolower(trim((string) ($lead->motivo_qualificacao ?? '')));
        $referrer = strtolower(trim((string) ($lead->referrer ?? '')));
        $wa_stat  = trim((string) ($lead->whatsapp_status ?? ''));
        $conv_id   = trim((string) ($lead->conversation_id ?? ''));
        $form_id   = trim((string) ($lead->formulario_id ?? ''));
        $camp_name = strtolower(trim((string) ($lead->campaign_name ?? '')));
        $lead_orig = strtolower(trim((string) ($lead->origem ?? '')));

        // 1. Google Ads Lead Form (Formulário Nativo / Extensão de Anúncio / Campanha Formulário Google)
        $is_lead_form = (
            $utm_src === 'google_lead_form' ||
            $utm_src === 'google-lead-form' ||
            strpos($utm_src, 'lead_form') !== false ||
            $utm_med === 'lead_form' ||
            $utm_med === 'leadform' ||
            $utm_med === 'lead-form' ||
            strpos($form, 'lead form') !== false ||
            strpos($form, 'leadform') !== false ||
            strpos($form, 'formulario google') !== false ||
            strpos($form, 'formulário google') !== false ||
            strpos($form, 'formulario do google') !== false ||
            strpos($form, 'formulário do google') !== false ||
            strpos($form, 'google lead form') !== false ||
            strpos($form, 'google form') !== false ||
            strpos($origem, 'lead form') !== false ||
            strpos($origem, 'formulario google') !== false ||
            strpos($origem, 'formulário google') !== false ||
            strpos($origem, 'google_lead_form') !== false ||
            strpos($origem, 'google form') !== false ||
            strpos($lead_orig, 'lead form') !== false ||
            strpos($lead_orig, 'google ads lead form') !== false ||
            strpos($lead_orig, 'formulario google') !== false ||
            strpos($lead_orig, 'formulário google') !== false ||
            strpos($utm_camp, 'formulario google') !== false ||
            strpos($utm_camp, 'formulário google') !== false ||
            strpos($utm_camp, 'formulario_google') !== false ||
            strpos($utm_camp, 'formulario-google') !== false ||
            strpos($utm_camp, 'formulario do google') !== false ||
            strpos($utm_camp, 'formulário do google') !== false ||
            strpos($utm_camp, 'google_lead_form') !== false ||
            strpos($utm_camp, 'google-lead-form') !== false ||
            strpos($utm_camp, 'lead_form') !== false ||
            strpos($utm_camp, 'lead form') !== false ||
            strpos($utm_camp, 'leadform') !== false ||
            strpos($utm_camp, 'form google') !== false ||
            strpos($utm_camp, 'form_google') !== false ||
            strpos($utm_camp, 'google form') !== false ||
            strpos($camp_name, 'formulario google') !== false ||
            strpos($camp_name, 'formulário google') !== false ||
            strpos($camp_name, 'formulario_google') !== false ||
            strpos($camp_name, 'formulario-google') !== false ||
            strpos($camp_name, 'formulario do google') !== false ||
            strpos($camp_name, 'formulário do google') !== false ||
            strpos($camp_name, 'google_lead_form') !== false ||
            strpos($camp_name, 'google-lead-form') !== false ||
            strpos($camp_name, 'lead_form') !== false ||
            strpos($camp_name, 'lead form') !== false ||
            strpos($camp_name, 'leadform') !== false ||
            strpos($camp_name, 'form google') !== false ||
            strpos($camp_name, 'form_google') !== false ||
            strpos($camp_name, 'google form') !== false
        );

        if ($is_lead_form) {
            return 'google_lead_form';
        }

        // 2. ChatGPT Ads / OpenAI
        if (
            in_array($utm_src, ['chat-ads', 'chatgpt', 'chatgpt_ads', 'chat-gpt', 'openai', 'chat_ads']) ||
            strpos($utm_src, 'chat-ads') !== false ||
            strpos($utm_src, 'chatgpt') !== false ||
            strpos($utm_src, 'chat-gpt') !== false ||
            strpos($utm_camp, 'chatgpt') !== false ||
            strpos($utm_camp, 'chat-gpt') !== false ||
            strpos($form, 'chat ads') !== false ||
            strpos($form, 'chat-ads') !== false ||
            strpos($form, 'chatgpt') !== false ||
            strpos($origem, 'chat-gpt') !== false ||
            strpos($origem, 'chatgpt') !== false ||
            strpos($origem, 'utm_source=chat-ads') !== false ||
            strpos($referrer, 'chatgpt.com') !== false ||
            strpos($referrer, 'openai.com') !== false
        ) {
            return 'chatgpt';
        }

        // 3. Leads gerados diretamente a partir de Planilhas (sem formulário Elementor prévio do site)
        $is_planilha = (
            strpos($form, 'planilha') !== false ||
            strpos($origem, 'planilha:') !== false ||
            strpos($utm_src, 'planilha') !== false ||
            in_array($utm_src, ['planilha', 'planilha_google', 'planilha_meta', 'planilha_upload', 'planilha_sheets']) ||
            strpos($motivo, 'cadastrado via planilha') !== false ||
            strpos($motivo, 'importado via') !== false ||
            (!empty($lead->qualificacao_origem) && strpos(strtolower($lead->qualificacao_origem), 'planilha:') !== false && (empty($form_id) || strpos(strtolower($form_id), 'planilha') !== false))
        );

        if ($is_planilha && (empty($form_id) || strpos(strtolower($form_id), 'planilha') !== false)) {
            $is_google_sheet = (
                strpos($form, 'google') !== false ||
                strpos($utm_src, 'google') !== false ||
                strpos($origem, 'google') !== false ||
                !empty($gclid) ||
                !empty($gad_src)
            );

            $is_meta_sheet = (
                strpos($form, 'meta') !== false ||
                strpos($form, 'facebook') !== false ||
                strpos($form, 'instagram') !== false ||
                strpos($utm_src, 'meta') !== false ||
                strpos($utm_src, 'facebook') !== false ||
                strpos($utm_src, 'instagram') !== false ||
                strpos($origem, 'meta') !== false ||
                strpos($origem, 'facebook') !== false ||
                strpos($origem, 'instagram') !== false ||
                !empty($fbclid) ||
                (!empty($fbc) && strpos($fbc, 'fb.') !== false)
            );

            if ($is_google_sheet && !$is_meta_sheet) {
                return 'planilha_google';
            }
            if ($is_meta_sheet && !$is_google_sheet) {
                return 'planilha_meta';
            }
            if ($is_google_sheet) {
                return 'planilha_google';
            }
            if ($is_meta_sheet) {
                return 'planilha_meta';
            }
            return 'planilha';
        }

        // 4. WhatsApp & Meta Ads: No modelo de negócios, leads da Meta Ads chegam EXCLUSIVAMENTE via WhatsApp (Click-to-WhatsApp)
        $is_whatsapp_lead = (
            strpos($form, 'whatsapp') !== false ||
            !empty($wa_stat) ||
            !empty($conv_id) ||
            (!empty($origem) && strpos($origem, 'whatsapp') !== false) ||
            (!empty($lead->qualificacao_origem) && strpos(strtolower($lead->qualificacao_origem), 'whatsapp') !== false)
        );

        if ($is_whatsapp_lead) {
            $leadid_clean = trim((string) ($lead->leadid ?? ''));
            $ad_id_valid  = !empty($ad_id) && $ad_id !== $leadid_clean && strlen($ad_id) >= 7;

            // Se veio do WhatsApp e possui anúncio associado (referral, ad_id da Meta, fbclid ou UTM Meta)
            if ($ad_id_valid || !empty($fbclid) || strpos($utm_src, 'meta') !== false || strpos($utm_src, 'face') !== false || strpos($utm_src, 'insta') !== false) {
                return 'meta_ads';
            }
            return 'whatsapp';
        }

        // 5. Google Ads (Formulários do Site / Landing Pages):
        // Como o Meta Ads roda exclusivamente para WhatsApp, os formulários do site recebem tráfego do Google Ads
        // Todo lead de formulário do site que possui gclid OU qualquer UTM de campanha de tráfego pago pertence ao Google Ads
        $has_campaign_utm = (
            !empty($utm_src) &&
            !in_array($utm_src, ['organico', 'direto', 'site', 'none', 'direct', 'referral'])
        );

        if (
            !empty($gclid) ||
            !empty($gad_src) ||
            !empty($gbraid) ||
            !empty($wbraid) ||
            $has_campaign_utm ||
            in_array($utm_src, ['google', 'google_ads', 'google-ads', 'gads', 'adwords', 'googleads', 'google_cpc', 'google_search']) ||
            strpos($utm_src, 'google') !== false ||
            strpos($utm_src, 'gads') !== false ||
            strpos($utm_src, 'clique') !== false ||
            strpos($utm_src, 'aba-') !== false ||
            strpos($utm_src, 'search') !== false ||
            strpos($utm_src, 'pesquisa') !== false ||
            strpos($utm_src, 'pmax') !== false ||
            in_array($utm_med, ['cpc', 'ppc', 'search', 'pmax', 'display']) ||
            strpos($utm_camp, 'google') !== false ||
            strpos($utm_camp, 'gads') !== false ||
            strpos($form, 'google') !== false ||
            strpos($origem, 'gclid=') !== false
        ) {
            return 'google_ads';
        }

        return 'organico';
    }

    /**
     * Retorna informações de rótulo e estilo do canal
     *
     * @param string $channel
     * @return array ['label' => string, 'badge_class' => string, 'icon' => string, 'color' => string, 'bg' => string]
     */
    public static function get_channel_info($channel) {
        switch ($channel) {
            case 'google_lead_form':
                return [
                    'label'       => 'Google Lead Form',
                    'badge_class' => 'li-badge-google-form',
                    'icon'        => 'dashicons-feedback',
                    'dot'         => '📋',
                    'color'       => '#b45309',
                    'bg'          => '#fef3c7',
                ];
            case 'chatgpt':
            case 'chatgpt_ads':
                return [
                    'label'       => 'ChatGPT Ads',
                    'badge_class' => 'li-badge-chatgpt',
                    'icon'        => 'dashicons-format-chat',
                    'dot'         => '🤖',
                    'color'       => '#10a37f',
                    'bg'          => '#e6f7f2',
                ];
            case 'planilha_google':
                return [
                    'label'       => 'Planilha (Google Ads)',
                    'badge_class' => 'li-badge-planilha',
                    'icon'        => 'dashicons-media-spreadsheet',
                    'dot'         => '📊',
                    'color'       => '#7c3aed',
                    'bg'          => '#f5f3ff',
                ];
            case 'planilha_meta':
                return [
                    'label'       => 'Planilha (Meta Ads)',
                    'badge_class' => 'li-badge-planilha',
                    'icon'        => 'dashicons-media-spreadsheet',
                    'dot'         => '📊',
                    'color'       => '#8b5cf6',
                    'bg'          => '#f5f3ff',
                ];
            case 'planilha':
                return [
                    'label'       => 'Planilha (Importado)',
                    'badge_class' => 'li-badge-planilha',
                    'icon'        => 'dashicons-media-spreadsheet',
                    'dot'         => '📊',
                    'color'       => '#6d28d9',
                    'bg'          => '#ede9fe',
                ];
            case 'google_ads':
                return [
                    'label'       => 'Google Ads',
                    'badge_class' => 'li-badge-google',
                    'icon'        => 'dashicons-google',
                    'dot'         => '🟢',
                    'color'       => '#1a73e8',
                    'bg'          => '#e8f0fe',
                ];
            case 'meta_ads':
                return [
                    'label'       => 'Meta Ads',
                    'badge_class' => 'li-badge-meta',
                    'icon'        => 'dashicons-facebook',
                    'dot'         => '🔵',
                    'color'       => '#0866ff',
                    'bg'          => '#e7f3ff',
                ];
            case 'whatsapp':
                return [
                    'label'       => 'WhatsApp Direto',
                    'badge_class' => 'li-badge-whatsapp',
                    'icon'        => 'dashicons-format-chat',
                    'dot'         => '💬',
                    'color'       => '#15803d',
                    'bg'          => '#dcfce7',
                ];
            case 'organico':
            default:
                return [
                    'label'       => 'Direto / Site',
                    'badge_class' => 'li-badge-direct',
                    'icon'        => 'dashicons-admin-site',
                    'dot'         => '⚪',
                    'color'       => '#475569',
                    'bg'          => '#f1f5f9',
                ];
        }
    }

    /**
     * Retorna contadores agregados para dashboard e badges (com filtro opcional por canal, período de data, utm_source e instância)
     */
    public static function get_status_counts($channel = '', $date_start = '', $date_end = '', $utm_source = '', $instancia = '') {
        global $wpdb;
        $table = DbSchema::get_leads_table();
        $where = ['1=1'];
        $params = [];

        if (!empty($channel)) {
            $chan_sql = self::get_channel_sql_condition($channel);
            if (!empty($chan_sql)) {
                $where[] = $chan_sql;
            }
        }

        if (!empty($utm_source)) {
            $src_val = trim($utm_source);
            $src_like = '%' . $wpdb->esc_like($src_val) . '%';
            $where[] = "(utm_source = %s OR utm_source_first = %s OR utm_source LIKE %s OR pagina_origem LIKE %s)";
            $params[] = $src_val;
            $params[] = $src_val;
            $params[] = $src_like;
            $params[] = '%' . $wpdb->esc_like('utm_source=' . $src_val) . '%';
        }

        if (!empty($instancia)) {
            $inst_val = trim($instancia);
            if ($inst_val === 'none' || $inst_val === 'sem_instancia') {
                $where[] = "((instancia IS NULL OR TRIM(instancia) = '') AND (polo IS NULL OR TRIM(polo) = ''))";
            } else {
                $where[] = "(instancia = %s OR polo = %s)";
                $params[] = $inst_val;
                $params[] = $inst_val;
            }
        }

        if (!empty($date_start)) {
            $where[] = "data_cadastro >= %s";
            $params[] = $date_start;
        }

        if (!empty($date_end)) {
            $where[] = "data_cadastro <= %s";
            $params[] = $date_end;
        }

        $where_sql = implode(' AND ', $where);

        $query = "SELECT qualificacao_status, COUNT(*) as total FROM {$table} WHERE {$where_sql} GROUP BY qualificacao_status";
        $results = !empty($params) 
            ? $wpdb->get_results($wpdb->prepare($query, $params), OBJECT_K)
            : $wpdb->get_results($query, OBJECT_K);

        $total_query = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
        $total = !empty($params) 
            ? (int) $wpdb->get_var($wpdb->prepare($total_query, $params))
            : (int) $wpdb->get_var($total_query);

        return [
            'total'               => $total,
            'qualificado'         => isset($results['qualificado']) ? (int) $results['qualificado']->total : 0,
            'nao_qualificado'     => isset($results['nao_qualificado']) ? (int) $results['nao_qualificado']->total : 0,
            'pendente'            => isset($results['pendente']) ? (int) $results['pendente']->total : 0,
            'sem_correspondencia' => isset($results['sem_correspondencia']) ? (int) $results['sem_correspondencia']->total : 0,
        ];
    }

    /**
     * Retorna todas as utm_sources distintas cadastradas no banco de leads
     *
     * @return array
     */
    public static function get_distinct_utm_sources() {
        global $wpdb;
        $table = DbSchema::get_leads_table();
        $results = $wpdb->get_col("
            SELECT DISTINCT utm_source 
            FROM {$table} 
            WHERE utm_source IS NOT NULL AND TRIM(utm_source) != '' 
            ORDER BY utm_source ASC
        ");

        if (!is_array($results)) {
            $results = [];
        }

        // Também busca utm_source passadas dentro da URL da pagina_origem
        $url_sources = $wpdb->get_col("
            SELECT DISTINCT pagina_origem 
            FROM {$table} 
            WHERE pagina_origem LIKE '%utm_source=%' 
            LIMIT 50
        ");

        if (is_array($url_sources)) {
            foreach ($url_sources as $u) {
                $q = parse_url($u, PHP_URL_QUERY);
                if (!empty($q)) {
                    parse_str($q, $qp);
                    if (!empty($qp['utm_source'])) {
                        $results[] = sanitize_text_field($qp['utm_source']);
                    }
                }
            }
        }

        $clean = array_unique(array_filter(array_map('trim', $results)));
        sort($clean);
        return array_values($clean);
    }

    /**
     * Retorna todas as instâncias / polos distintos cadastrados no banco de leads
     *
     * @return array
     */
    public static function get_distinct_instances() {
        global $wpdb;
        $table = DbSchema::get_leads_table();

        $instances = $wpdb->get_col("
            SELECT DISTINCT instancia 
            FROM {$table} 
            WHERE instancia IS NOT NULL AND TRIM(instancia) != '' 
            ORDER BY instancia ASC
        ");

        $polos = $wpdb->get_col("
            SELECT DISTINCT polo 
            FROM {$table} 
            WHERE polo IS NOT NULL AND TRIM(polo) != '' 
            ORDER BY polo ASC
        ");

        $merged = array_unique(array_filter(array_merge((array) $instances, (array) $polos)));
        sort($merged, SORT_NATURAL | SORT_FLAG_CASE);

        return array_values($merged);
    }

    /**
     * Retorna resumo comparativo direto entre Google Ads e Meta Ads
     */
    public static function get_channel_comparison_summary($date_start = '', $date_end = '') {
        global $wpdb;
        $table = DbSchema::get_leads_table();

        $where_date = '1=1';
        $params = [];
        if (!empty($date_start)) {
            $where_date .= " AND data_cadastro >= %s";
            $params[] = $date_start;
        }
        if (!empty($date_end)) {
            $where_date .= " AND data_cadastro <= %s";
            $params[] = $date_end;
        }

        $chatgpt_cond   = self::get_channel_sql_condition('chatgpt');
        $planilha_cond  = self::get_channel_sql_condition('planilha');
        $lead_form_cond = self::get_channel_sql_condition('google_lead_form');
        $google_cond    = self::get_channel_sql_condition('google_ads');
        $meta_cond      = self::get_channel_sql_condition('meta_ads');
        $wa_cond        = self::get_channel_sql_condition('whatsapp');

        $sql = "SELECT 
            CASE 
                WHEN {$chatgpt_cond} THEN 'chatgpt'
                WHEN {$planilha_cond} THEN 'planilha'
                WHEN {$lead_form_cond} THEN 'google_lead_form'
                WHEN {$google_cond} THEN 'google_ads'
                WHEN {$meta_cond} THEN 'meta_ads'
                WHEN {$wa_cond} THEN 'whatsapp'
                ELSE 'organico'
            END as canal,
            COUNT(*) as total_leads,
            SUM(CASE WHEN qualificacao_status = 'qualificado' THEN 1 ELSE 0 END) as qualificados,
            SUM(CASE WHEN qualificacao_status = 'nao_qualificado' THEN 1 ELSE 0 END) as nao_qualificados,
            SUM(CASE WHEN qualificacao_status = 'pendente' THEN 1 ELSE 0 END) as pendentes
        FROM {$table}
        WHERE {$where_date}
        GROUP BY canal";

        if (!empty($params)) {
            $sql = $wpdb->prepare($sql, $params);
        }

        $results = $wpdb->get_results($sql, OBJECT_K);

        $default_item = function($canal) {
            return (object) [
                'canal'            => $canal,
                'total_leads'      => 0,
                'qualificados'     => 0,
                'nao_qualificados' => 0,
                'pendentes'        => 0,
                'taxa'             => 0,
            ];
        };

        $channels = ['google_ads', 'google_lead_form', 'meta_ads', 'whatsapp', 'planilha', 'organico'];
        $formatted = [];

        foreach ($channels as $c) {
            $row = isset($results[$c]) ? $results[$c] : $default_item($c);
            $total = (int) $row->total_leads;
            $qual  = (int) $row->qualificados;
            $row->taxa = $total > 0 ? round(($qual / $total) * 100, 1) : 0;
            $formatted[$c] = $row;
        }

        return $formatted;
    }

    /**
     * Exclui leads em massa por lista de IDs
     *
     * @param array $ids
     * @return int Quantidade de leads excluídos
     */
    public static function delete_leads_by_ids($ids) {
        global $wpdb;
        if (empty($ids) || !is_array($ids)) {
            return 0;
        }

        $clean_ids = array_filter(array_map('intval', $ids));
        if (empty($clean_ids)) {
            return 0;
        }

        $leads_table   = DbSchema::get_leads_table();
        $history_table = DbSchema::get_history_table();

        $placeholders = implode(',', array_fill(0, count($clean_ids), '%d'));

        // Remove histórico de auditoria correspondente
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$history_table} WHERE lead_id IN ({$placeholders})",
            $clean_ids
        ));

        // Remove os leads da tabela principal
        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$leads_table} WHERE id IN ({$placeholders})",
            $clean_ids
        ));

        Logger::info('Leads', "Exclusão em massa: {$deleted} lead(s) removido(s) pelo usuário #" . get_current_user_id(), [
            'ids_amostra' => array_slice($clean_ids, 0, 10),
            'total'       => $deleted,
        ]);

        return (int) $deleted;
    }

    /**
     * Exclui todos os leads que correspondem aos filtros atuais
     *
     * @param array $args Filtros (search, status, channel, campaign, etc.)
     * @return int Quantidade de leads excluídos
     */
    public static function delete_all_by_filters($args = []) {
        global $wpdb;
        $leads_table = DbSchema::get_leads_table();

        $where = ['1=1'];
        $params = [];

        if (!empty($args['search'])) {
            $search = '%' . $wpdb->esc_like(trim($args['search'])) . '%';
            $where[] = "(nome LIKE %s OR email LIKE %s OR telefone LIKE %s OR telefone_normalizado LIKE %s OR area_interesse LIKE %s)";
            $params[] = $search;
            $params[] = $search;
            $params[] = $search;
            $params[] = $search;
            $params[] = $search;
        }

        if (!empty($args['status'])) {
            $where[] = "qualificacao_status = %s";
            $params[] = $args['status'];
        }

        if (!empty($args['instancia'])) {
            $inst_val = trim($args['instancia']);
            if ($inst_val === 'none' || $inst_val === 'sem_instancia') {
                $where[] = "((instancia IS NULL OR TRIM(instancia) = '') AND (polo IS NULL OR TRIM(polo) = ''))";
            } else {
                $where[] = "(instancia = %s OR polo = %s)";
                $params[] = $inst_val;
                $params[] = $inst_val;
            }
        }

        if (!empty($args['utm_source'])) {
            $src_val = trim($args['utm_source']);
            $src_like = '%' . $wpdb->esc_like($src_val) . '%';
            $where[] = "(utm_source = %s OR utm_source_first = %s OR utm_source LIKE %s OR pagina_origem LIKE %s)";
            $params[] = $src_val;
            $params[] = $src_val;
            $params[] = $src_like;
            $params[] = '%' . $wpdb->esc_like('utm_source=' . $src_val) . '%';
        }

        if (!empty($args['campaign'])) {
            $where[] = "utm_campaign = %s";
            $params[] = $args['campaign'];
        }

        if (!empty($args['channel'])) {
            $chan = sanitize_key($args['channel']);
            $chan_sql = self::get_channel_sql_condition($chan);
            if (!empty($chan_sql)) {
                $where[] = $chan_sql;
            }
        }

        if (!empty($args['date_from'])) {
            $where[] = "data_cadastro >= %s";
            $params[] = $args['date_from'] . (strlen($args['date_from']) === 10 ? ' 00:00:00' : '');
        }

        if (!empty($args['date_to'])) {
            $where[] = "data_cadastro <= %s";
            $params[] = $args['date_to'] . (strlen($args['date_to']) === 10 ? ' 23:59:59' : '');
        }

        $where_sql = implode(' AND ', $where);

        $sql_ids = "SELECT id FROM {$leads_table} WHERE {$where_sql}";
        if (!empty($params)) {
            $sql_ids = $wpdb->prepare($sql_ids, $params);
        }
        $target_ids = $wpdb->get_col($sql_ids);

        if (empty($target_ids)) {
            return 0;
        }

        return self::delete_leads_by_ids($target_ids);
    }

    /**
     * Repara leads cadastrados com "Sem nome" a partir de arquivos CSV do Elementor
     *
     * @return array ['repaired' => int, 'total_missing' => int, 'files_scanned' => int]
     */
    /**
     * Corrige leads no banco de dados onde a instância ou polo foi gravada erroneamente
     * na coluna tipo_curso ou area_interesse.
     *
     * @return int Quantidade de leads corrigidos
     */
    public static function repair_courses_and_instances() {
        global $wpdb;
        $table = DbSchema::get_leads_table();

        // 0. Auto-cura: Corrige datas de cadastro corrompidas por testes antigos da Meta (ex: mock de 2017)
        $wpdb->query("UPDATE {$table} SET data_cadastro = created_at WHERE data_cadastro < '2020-01-01' AND created_at >= '2024-01-01'");

        // 0. Auto-cura: Corrige datas de cadastro corrompidas por testes antigos da Meta (ex: mock de 2017)
        $wpdb->query("UPDATE {$table} SET data_cadastro = created_at WHERE data_cadastro < '2020-01-01' AND created_at >= '2024-01-01'");

        // 1. Remove ad_id quando idêntico ao leadid (resquício de Elementor ID ou importação)
        $wpdb->query("UPDATE {$table} SET ad_id = '' WHERE ad_id IS NOT NULL AND leadid IS NOT NULL AND ad_id != '' AND ad_id = leadid");
        // Remove ad_id indevido de leads de formulários do site (Elementor)
        $wpdb->query("UPDATE {$table} SET ad_id = '' WHERE pagina_origem NOT LIKE '%whatsapp%' AND formulario_nome NOT LIKE '%whatsapp%' AND (whatsapp_status IS NULL OR whatsapp_status = '') AND (conversation_id IS NULL OR conversation_id = '') AND (LENGTH(ad_id) < 7 OR ad_id = leadid)");
        $leads = $wpdb->get_results("SELECT id, nome, tipo_curso, area_interesse, polo, instancia, pagina_origem, utm_source, utm_campaign, formulario_nome FROM {$table} WHERE (tipo_curso != '' OR area_interesse != '') LIMIT 2000");

        $fixed_count = 0;
        $known_instances = ['sao paulo', 'são paulo', 'sp', 'faveni', 'unifaveni', 'uniabeu', 'cerquilho', 'vni'];

        foreach ($leads as $l) {
            $updates = [];
            $inst_val = strtolower(trim((string) ($l->instancia ?: $l->polo)));
            $tipo = strtolower(trim((string) $l->tipo_curso));
            $area = strtolower(trim((string) $l->area_interesse));

            $is_tipo_instance = ($tipo !== '' && ($tipo === $inst_val || in_array($tipo, $known_instances, true)));
            $is_area_instance = ($area !== '' && ($area === $inst_val || in_array($area, $known_instances, true)));

            if ($is_tipo_instance || $is_area_instance) {
                // Preserva a instância caso estivesse vazia
                if (empty($l->instancia)) {
                    $found_inst = $is_tipo_instance ? $l->tipo_curso : $l->area_interesse;
                    $updates['instancia'] = sanitize_text_field($found_inst);
                }
                if (empty($l->polo)) {
                    $found_inst = $is_tipo_instance ? $l->tipo_curso : $l->area_interesse;
                    $updates['polo'] = sanitize_text_field($found_inst);
                }

                // Resolve o curso real (por URL, UTMs, etc.)
                $resolved = self::resolve_course($l);
                $updates['tipo_curso'] = ($resolved !== '—') ? $resolved : '';
                $updates['area_interesse'] = '';

                $wpdb->update($table, $updates, ['id' => $l->id]);
                $fixed_count++;
            }
        }

        Logger::info('Leads', "Reparação de Cursos e Instâncias concluída: {$fixed_count} leads corrigidos com sucesso.");
        return $fixed_count;
    }

    public static function repair_missing_names_from_elementor_files() {
        global $wpdb;
        $leads_table   = DbSchema::get_leads_table();
        $history_table = DbSchema::get_lead_history_table();

        // 1. Localiza arquivos CSV do Elementor em caminhos estratégicos
        $search_dirs = [
            dirname(LEAD_INTELLIGENCE_PLUGIN_DIR), // Raiz do projeto
            LEAD_INTELLIGENCE_PLUGIN_DIR,          // Diretório do plugin
            sys_get_temp_dir(),                    // Diretório temporário
        ];

        $upload_dir = wp_upload_dir();
        if (!empty($upload_dir['basedir'])) {
            $search_dirs[] = $upload_dir['basedir'];
            $search_dirs[] = $upload_dir['basedir'] . '/elementor';
        }

        $files = [];
        foreach (array_unique($search_dirs) as $dir) {
            if (!is_dir($dir)) continue;
            $found = glob($dir . '/*elementor*.csv');
            if ($found) {
                $files = array_merge($files, $found);
            }
            $found_generic = glob($dir . '/*.csv');
            if ($found_generic) {
                foreach ($found_generic as $gf) {
                    if (strpos(basename($gf), 'elementor') !== false || strpos(basename($gf), 'submission') !== false) {
                        $files[] = $gf;
                    }
                }
            }
        }
        $files = array_unique($files);

        if (empty($files)) {
            return ['repaired' => 0, 'total_missing' => 0, 'files_scanned' => 0];
        }

        // 2. Extrai pares [Telefone/Email -> Nome] dos arquivos
        $names_by_phone = [];
        $names_by_email = [];

        foreach ($files as $file_path) {
            try {
                \LeadIntelligence\Qualification\SpreadsheetParser::parse_all($file_path, function ($row) use (&$names_by_phone, &$names_by_email) {
                    $nome  = '';
                    $tel   = '';
                    $email = '';

                    foreach ($row as $k => $v) {
                        $raw_k   = preg_replace('/^\xEF\xBB\xBF/', '', (string) $k);
                        $clean_k = strtolower(trim($raw_k, " \t\n\r\0\x0B\"'“”«»"));
                        $clean_k = str_replace(['á', 'à', 'ã', 'â', 'é', 'ê', 'í', 'ó', 'ô', 'õ', 'ú', 'ç'], ['a', 'a', 'a', 'a', 'e', 'e', 'i', 'o', 'o', 'o', 'u', 'c'], $clean_k);
                        $val     = trim(trim((string) $v), "\"'“”«»");

                        if (empty($val)) continue;

                        if (($clean_k === 'nome' || $clean_k === 'name' || $clean_k === 'nome completo') ||
                            (strpos($clean_k, 'nome') !== false && strpos($clean_k, 'form') === false && strpos($clean_k, 'campan') === false)) {
                            if (empty($nome)) $nome = $val;
                        } elseif ($clean_k === 'email' || strpos($clean_k, 'email') !== false) {
                            if (empty($email)) $email = strtolower($val);
                        } elseif ($clean_k === 'telefone' || strpos($clean_k, 'telef') !== false || strpos($clean_k, 'celular') !== false || strpos($clean_k, 'whats') !== false) {
                            if (empty($tel)) $tel = $val;
                        }
                    }

                    if (!empty($nome)) {
                        if (!empty($tel)) {
                            $phone_norm = \LeadIntelligence\PhoneNormalizer::normalize($tel);
                            if (!empty($phone_norm)) {
                                $variations = \LeadIntelligence\PhoneNormalizer::get_lookup_variations($phone_norm);
                                foreach ($variations as $var) {
                                    $names_by_phone[$var] = $nome;
                                }
                            }
                        }
                        if (!empty($email) && is_email($email)) {
                            $names_by_email[$email] = $nome;
                        }
                    }
                });
            } catch (\Throwable $e) {
                // Ignora arquivo individual com erro
            }
        }

        // 3. Busca no banco todos os leads que estão sem nome
        $missing_leads = $wpdb->get_results(
            "SELECT id, telefone_normalizado, telefone, email, nome 
             FROM {$leads_table} 
             WHERE nome IS NULL OR nome = '' OR nome = 'Sem nome' OR nome = 'Sem Nome' OR nome = 'sem nome'"
        );

        $repaired = 0;
        $current_user_id = get_current_user_id();

        foreach ($missing_leads as $lead) {
            $matched_name = '';

            // Match por telefone normalizado
            if (!empty($lead->telefone_normalizado) && isset($names_by_phone[$lead->telefone_normalizado])) {
                $matched_name = $names_by_phone[$lead->telefone_normalizado];
            } elseif (!empty($lead->telefone)) {
                $tel_norm = \LeadIntelligence\PhoneNormalizer::normalize($lead->telefone);
                if (!empty($tel_norm) && isset($names_by_phone[$tel_norm])) {
                    $matched_name = $names_by_phone[$tel_norm];
                }
            }

            // Match por e-mail
            if (empty($matched_name) && !empty($lead->email)) {
                $clean_em = strtolower(trim($lead->email));
                if (isset($names_by_email[$clean_em])) {
                    $matched_name = $names_by_email[$clean_em];
                }
            }

            if (!empty($matched_name)) {
                $wpdb->update(
                    $leads_table,
                    [
                        'nome'       => sanitize_text_field($matched_name),
                        'updated_at' => current_time('mysql'),
                    ],
                    ['id' => (int) $lead->id]
                );

                $wpdb->insert($history_table, [
                    'lead_id'        => (int) $lead->id,
                    'campo'          => 'nome',
                    'valor_anterior' => $lead->nome,
                    'valor_novo'     => sanitize_text_field($matched_name),
                    'origem'         => 'reparo_planilha_elementor',
                    'usuario_id'     => $current_user_id,
                    'created_at'     => current_time('mysql'),
                ]);

                $repaired++;
            }
        }

        // Também corrige resquício de lead_id que foi salvo erroneamente no campo ad_id
        $wpdb->query("UPDATE {$leads_table} SET ad_id = '' WHERE ad_id != '' AND leadid != '' AND ad_id = leadid");

        Logger::info('Leads', "Reparo de nomes concluído: {$repaired} leads atualizados de " . count($missing_leads) . " pendentes.", [
            'files_scanned' => count($files),
            'repaired'      => $repaired,
        ]);

        return [
            'repaired'      => $repaired,
            'total_missing' => count($missing_leads),
            'files_scanned' => count($files),
        ];
    }

    /**
     * Registra ou atualiza o gasto diário de uma campanha (Upsert seguro)
     */
    public static function record_campaign_cost($data) {
        global $wpdb;
        $table = DbSchema::get_costs_table();

        $canal         = sanitize_key($data['canal'] ?? 'google_ads');
        $campaign_id   = sanitize_text_field($data['campaign_id'] ?? '');
        $campaign_name = sanitize_text_field($data['campaign_name'] ?? '');
        $date          = sanitize_text_field($data['date'] ?? current_time('Y-m-d'));
        $cost          = (float) ($data['cost'] ?? 0.00);
        $clicks        = (int) ($data['clicks'] ?? 0);
        $impressions   = (int) ($data['impressions'] ?? 0);
        $cpc           = (float) ($data['cpc'] ?? ($clicks > 0 ? round($cost / $clicks, 2) : 0.00));
        $ctr           = (float) ($data['ctr'] ?? ($impressions > 0 ? round(($clicks / $impressions) * 100, 2) : 0.00));
        $conversions   = (float) ($data['conversions'] ?? 0.00);

        if (empty($campaign_id) && empty($campaign_name)) {
            return false;
        }

        if (empty($campaign_id)) {
            $campaign_id = md5($campaign_name);
        }

        $sql = "INSERT INTO {$table} 
            (canal, campaign_id, campaign_name, date, cost, clicks, impressions, cpc, ctr, conversions, synced_at)
            VALUES (%s, %s, %s, %s, %f, %d, %d, %f, %f, %f, %s)
            ON DUPLICATE KEY UPDATE 
                campaign_name = VALUES(campaign_name),
                cost = VALUES(cost),
                clicks = VALUES(clicks),
                impressions = VALUES(impressions),
                cpc = VALUES(cpc),
                ctr = VALUES(ctr),
                conversions = VALUES(conversions),
                synced_at = VALUES(synced_at)";

        return $wpdb->query($wpdb->prepare(
            $sql,
            $canal,
            $campaign_id,
            $campaign_name,
            $date,
            $cost,
            $clicks,
            $impressions,
            $cpc,
            $ctr,
            $conversions,
            current_time('mysql')
        ));
    }

    /**
     * Retorna o investimento total no canal para um determinado período
     */
    public static function get_total_cost($canal = 'google_ads', $date_start = '', $date_end = '') {
        global $wpdb;
        $table = DbSchema::get_costs_table();
        $where = ['canal = %s'];
        $params = [$canal];

        if (!empty($date_start)) {
            $where[] = "date >= %s";
            $params[] = substr($date_start, 0, 10);
        }
        if (!empty($date_end)) {
            $where[] = "date <= %s";
            $params[] = substr($date_end, 0, 10);
        }

        $where_sql = implode(' AND ', $where);
        $sql = "SELECT COALESCE(SUM(cost), 0) FROM {$table} WHERE {$where_sql}";
        return (float) $wpdb->get_var($wpdb->prepare($sql, $params));
    }

    /**
     * Retorna o consolidado de gastos agrupado por campanha
     */
    public static function get_campaign_costs_summary($canal = 'google_ads', $date_start = '', $date_end = '') {
        global $wpdb;
        $table = DbSchema::get_costs_table();
        $where = ['canal = %s'];
        $params = [$canal];

        if (!empty($date_start)) {
            $where[] = "date >= %s";
            $params[] = substr($date_start, 0, 10);
        }
        if (!empty($date_end)) {
            $where[] = "date <= %s";
            $params[] = substr($date_end, 0, 10);
        }

        $where_sql = implode(' AND ', $where);
        $sql = "SELECT 
                    campaign_name,
                    campaign_id,
                    SUM(cost) as total_cost,
                    SUM(clicks) as total_clicks,
                    SUM(impressions) as total_impressions,
                    MAX(synced_at) as last_sync
                FROM {$table} 
                WHERE {$where_sql} 
                GROUP BY campaign_name, campaign_id 
                ORDER BY total_cost DESC";

        return $wpdb->get_results($wpdb->prepare($sql, $params));
    }

    /**
     * Atualiza qualificação ou venda de um lead e despacha na hora para a Meta Conversions API (CAPI)
     *
     * @param int $lead_id
     * @param string $action 'qualificar' | 'desqualificar' | 'pendente' | 'venda' | 'remover_venda'
     * @param float|null $valor_venda
     * @return array
     */
    public static function update_lead_status_and_capi($lead_id, $action, $valor_venda = null) {
        global $wpdb;
        $table = DbSchema::get_leads_table();
        $history_table = DbSchema::get_history_table();

        $lead = self::find_by_id($lead_id);
        if (!$lead) {
            return [
                'success' => false,
                'message' => 'Lead não localizado no banco de dados.',
            ];
        }

        $now = current_time('mysql');
        $user_id = get_current_user_id();
        $updates = ['updated_at' => $now];
        $history = [];
        $meta_event_to_send = null;

        $old_status = (string) ($lead->qualificacao_status ?? 'pendente');
        $old_etapa  = (string) ($lead->etapa_funil ?? '');
        $old_is_sale = !empty($lead->capi_purchase_sent) || stripos($old_etapa, 'venda') !== false || stripos($old_etapa, 'matr') !== false;

        switch ($action) {
            case 'qualificar':
                $new_status = 'qualificado';
                $new_etapa  = $old_is_sale ? $old_etapa : 'Qualificado';
                $updates['qualificacao_status'] = $new_status;
                $updates['etapa_funil']         = $new_etapa;
                $updates['qualificacao_data']   = $now;
                $updates['qualificacao_origem'] = 'manual_meta_ads';
                $meta_event_to_send = 'LeadQualified';
                break;

            case 'desqualificar':
                $new_status = 'nao_qualificado';
                $new_etapa  = 'Desqualificado';
                $updates['qualificacao_status'] = $new_status;
                $updates['etapa_funil']         = $new_etapa;
                $updates['qualificacao_data']   = $now;
                $updates['qualificacao_origem'] = 'manual_meta_ads';
                $updates['capi_purchase_sent']  = 0;
                $meta_event_to_send = 'LeadDisqualified';
                break;

            case 'pendente':
                $new_status = 'pendente';
                $new_etapa  = 'Formulário Enviado';
                $updates['qualificacao_status']    = $new_status;
                $updates['etapa_funil']            = $new_etapa;
                $updates['capi_purchase_sent']     = 0;
                $updates['capi_disqualified_sent'] = 0;
                break;

            case 'venda':
                $new_status = 'qualificado';
                $new_etapa  = 'Matrícula Realizada';
                $updates['qualificacao_status']    = $new_status;
                $updates['etapa_funil']            = $new_etapa;
                $updates['qualificacao_data']      = $now;
                $updates['qualificacao_origem']    = 'manual_meta_ads';
                $updates['capi_disqualified_sent'] = 0;
                if ($valor_venda !== null && (float) $valor_venda > 0) {
                    $updates['valor_venda'] = (float) $valor_venda;
                }
                $meta_event_to_send = 'Purchase';
                break;

            case 'remover_venda':
                $new_status = ($old_status === 'nao_qualificado') ? 'nao_qualificado' : 'qualificado';
                $new_etapa  = ($new_status === 'nao_qualificado') ? 'Desqualificado' : 'Qualificado';
                $updates['etapa_funil']        = $new_etapa;
                $updates['capi_purchase_sent'] = 0;
                break;

            default:
                return [
                    'success' => false,
                    'message' => 'Ação de qualificação inválida.',
                ];
        }

        // Registro de Auditoria
        if (isset($updates['qualificacao_status']) && $updates['qualificacao_status'] !== $old_status) {
            $history[] = [
                'lead_id'        => $lead_id,
                'campo'          => 'qualificacao_status',
                'valor_anterior' => $old_status,
                'valor_novo'     => $updates['qualificacao_status'],
                'origem'         => 'manual_meta_ads',
                'usuario_id'     => $user_id,
                'created_at'     => $now,
            ];
        }

        if (isset($updates['etapa_funil']) && $updates['etapa_funil'] !== $old_etapa) {
            $history[] = [
                'lead_id'        => $lead_id,
                'campo'          => 'etapa_funil',
                'valor_anterior' => $old_etapa,
                'valor_novo'     => $updates['etapa_funil'],
                'origem'         => 'manual_meta_ads',
                'usuario_id'     => $user_id,
                'created_at'     => $now,
            ];
        }

        $wpdb->update($table, $updates, ['id' => $lead_id]);

        foreach ($history as $h) {
            $wpdb->insert($history_table, $h);
        }

        $updated_lead = self::find_by_id($lead_id);

        // Despacho imediato para a Meta CAPI
        $capi_result = null;
        if ($meta_event_to_send === 'LeadQualified') {
            $capi_result = \LeadIntelligence\MetaCapi\CapiService::send_lead_qualified_event($updated_lead);
            if (!empty($capi_result['success'])) {
                $wpdb->update($table, [
                    'capi_qualified_sent' => 1,
                    'capi_qualified_time' => $now,
                    'capi_event_id'       => $capi_result['event_id'] ?? '',
                ], ['id' => $lead_id]);
                $updated_lead->capi_qualified_sent = 1;
                $updated_lead->capi_qualified_time = $now;
            }
            // Disparo na OpenAI CAPI
            \LeadIntelligence\OpenAiCapi\OpenAiCapiQueue::enqueue_qualified($lead_id);
        } elseif ($meta_event_to_send === 'Purchase') {
            if (empty($updated_lead->capi_qualified_sent)) {
                $q_res = \LeadIntelligence\MetaCapi\CapiService::send_lead_qualified_event($updated_lead);
                if (!empty($q_res['success'])) {
                    $wpdb->update($table, [
                        'capi_qualified_sent' => 1,
                        'capi_qualified_time' => $now,
                    ], ['id' => $lead_id]);
                    $updated_lead->capi_qualified_sent = 1;
                }
            }

            $capi_result = \LeadIntelligence\MetaCapi\CapiService::send_purchase_event($updated_lead, $valor_venda);
            if (!empty($capi_result['success'])) {
                $wpdb->update($table, [
                    'capi_purchase_sent' => 1,
                    'capi_purchase_time' => $now,
                    'capi_event_id'      => $capi_result['event_id'] ?? '',
                ], ['id' => $lead_id]);
                $updated_lead->capi_purchase_sent = 1;
                $updated_lead->capi_purchase_time = $now;
            }

            // Disparo na OpenAI CAPI (evento order_created)
            \LeadIntelligence\OpenAiCapi\OpenAiCapiQueue::enqueue_purchase($lead_id, $valor_venda);
        } elseif ($meta_event_to_send === 'LeadDisqualified') {
            $capi_result = \LeadIntelligence\MetaCapi\CapiService::send_lead_disqualified_event($updated_lead);
            if (!empty($capi_result['success'])) {
                $wpdb->update($table, [
                    'capi_disqualified_sent' => 1,
                    'capi_disqualified_time' => $now,
                    'capi_event_id'          => $capi_result['event_id'] ?? '',
                ], ['id' => $lead_id]);
                $updated_lead->capi_disqualified_sent = 1;
                $updated_lead->capi_disqualified_time = $now;
            }
        }

        Logger::info('Leads', "Lead #{$lead_id} teve status atualizado para '{$action}' via Painel Meta Ads.", [
            'status'      => $updated_lead->qualificacao_status,
            'etapa'       => $updated_lead->etapa_funil,
            'capi_event'  => $meta_event_to_send,
            'capi_result' => $capi_result ? ($capi_result['success'] ? 'sucesso' : 'falha') : 'nao_aplicavel',
        ]);

        return [
            'success'     => true,
            'action'      => $action,
            'lead'        => $updated_lead,
            'capi_result' => $capi_result,
        ];
    }

    /**
     * Identifica e unifica leads duplicados pelo mesmo telefone (concorrência de webhooks)
     * Consolida dados, mensagens e histórico, removendo duplicados fantasmas
     *
     * @return array
     */
    public static function deduplicate_whatsapp_leads() {
        global $wpdb;
        $leads_table    = DbSchema::get_leads_table();
        $whatsapp_table = DbSchema::get_whatsapp_table();
        $history_table  = DbSchema::get_history_table();

        // Busca telefones que possuem mais de 1 lead cadastrado ESTRITAMENTE de WhatsApp (evita tocar em Google Ads ou outros canais)
        $dupes = $wpdb->get_results(
            "SELECT telefone_normalizado, COUNT(*) as total_dupes, GROUP_CONCAT(id ORDER BY id ASC) as ids_list 
             FROM {$leads_table} 
             WHERE telefone_normalizado != '' 
               AND (formulario_nome LIKE '%WhatsApp%' OR formulario_nome = 'Click-to-WhatsApp Ads')
               AND (utm_source IS NULL OR utm_source NOT IN ('google', 'google_ads', 'gads', 'demanda-mkt', 'online-19-10-26'))
               AND (gclid IS NULL OR gclid = '')
             GROUP BY telefone_normalizado 
             HAVING total_dupes > 1 
             ORDER BY total_dupes DESC LIMIT 50"
        );

        if (empty($dupes)) {
            return ['unified' => 0, 'cleaned' => 0];
        }

        $unified_count = 0;
        $cleaned_count = 0;

        foreach ($dupes as $d) {
            $ids = array_map('intval', explode(',', $d->ids_list));
            if (count($ids) < 2) {
                continue;
            }

            // O lead mestre (keep_id) será o primeiro cadastrado
            $master_id = $ids[0];
            $master = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$leads_table} WHERE id = %d", $master_id));
            if (!$master) {
                continue;
            }

            $other_ids = array_slice($ids, 1);
            $master_updates = [];

            // Se o lead mestre tiver nome genérico ("Lead WhatsApp..."), busca se algum dos outros tem nome real
            $master_has_placeholder_name = empty($master->nome) || in_array(trim($master->nome), ['Lead WhatsApp (Meta Ads)', 'Sem nome', 'Lead WhatsApp'], true) || preg_match('/^Lead WhatsApp/i', trim($master->nome));

            foreach ($other_ids as $sub_id) {
                $sub = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$leads_table} WHERE id = %d", $sub_id));
                if (!$sub) {
                    continue;
                }

                // Resgata o nome real se o sub tiver
                $sub_has_real_name = !empty($sub->nome) && !in_array(trim($sub->nome), ['Lead WhatsApp (Meta Ads)', 'Sem nome', 'Lead WhatsApp'], true) && !preg_match('/^Lead WhatsApp/i', trim($sub->nome));
                if ($master_has_placeholder_name && $sub_has_real_name) {
                    $master_updates['nome'] = $sub->nome;
                    $master->nome = $sub->nome;
                    $master_has_placeholder_name = false;
                }

                // Resgata Ad ID real (numérico) se o master estiver vazio ou for hash de conversa
                $master_has_conv_hash = (!empty($master->ad_id) && !preg_match('/^[0-9]{8,25}$/', (string) $master->ad_id));
                $sub_has_numeric_ad = (!empty($sub->ad_id) && preg_match('/^[0-9]{8,25}$/', (string) $sub->ad_id));
                if ((empty($master->ad_id) || $master_has_conv_hash) && $sub_has_numeric_ad) {
                    $master_updates['ad_id'] = $sub->ad_id;
                    $master->ad_id = $sub->ad_id;
                }

                // Se o master tiver hash de conversa em ad_id e nenhum sub tiver ad_id numérico, limpa para não ficar "Ad #de2de6..."
                if ($master_has_conv_hash && !$sub_has_numeric_ad) {
                    if (empty($master->conversation_id)) {
                        $master_updates['conversation_id'] = $master->ad_id;
                    }
                    $master_updates['ad_id'] = '';
                }

                // Resgata outros campos se o master estiver vazio
                foreach (['campaign_id', 'campaign_name', 'adset_id', 'adset_name', 'ad_name', 'tipo_curso', 'area_interesse', 'email', 'pagina_origem', 'qualificacao_status', 'etapa_funil', 'polo', 'instancia'] as $f) {
                    if (empty($master->$f) && !empty($sub->$f)) {
                        $master_updates[$f] = $sub->$f;
                        $master->$f = $sub->$f;
                    }
                }

                // Reatribui histórico e mensagens do WhatsApp para o lead mestre
                $wpdb->update($whatsapp_table, ['lead_id' => $master_id], ['lead_id' => $sub_id]);
                $wpdb->update($history_table, ['lead_id' => $master_id], ['lead_id' => $sub_id]);

                // Remove o registro duplicado
                $wpdb->delete($leads_table, ['id' => $sub_id]);
                $cleaned_count++;
            }

            // Se o master ainda estiver com hash de conversa em ad_id, limpa
            if (!empty($master->ad_id) && !preg_match('/^[0-9]{8,25}$/', (string) $master->ad_id)) {
                if (empty($master->conversation_id)) {
                    $master_updates['conversation_id'] = $master->ad_id;
                }
                $master_updates['ad_id'] = '';
            }

            // Tenta resgatar nome do perfil do WhatsApp em wp_li_whatsapp_messages se o master ainda estiver sem nome
            if ($master_has_placeholder_name) {
                $raw_msg = $wpdb->get_row($wpdb->prepare(
                    "SELECT payload_bruto FROM {$whatsapp_table} WHERE (lead_id = %d OR telefone_normalizado = %s) AND payload_bruto LIKE '%profile%' ORDER BY id DESC LIMIT 1",
                    $master_id,
                    $master->telefone_normalizado
                ));
                if ($raw_msg && !empty($raw_msg->payload_bruto)) {
                    $p_arr = json_decode($raw_msg->payload_bruto, true);
                    $contacts = $p_arr['contacts'] ?? ($p_arr['entry'][0]['changes'][0]['value']['contacts'] ?? []);
                    if (!empty($contacts[0]['profile']['name'])) {
                        $real_profile_name = sanitize_text_field($contacts[0]['profile']['name']);
                        if (!empty($real_profile_name)) {
                            $master_updates['nome'] = $real_profile_name;
                        }
                    }
                }
            }

            // Tenta resgatar ad_id numérico real de referral se ainda não tiver
            if (empty($master->ad_id) && empty($master_updates['ad_id'])) {
                $raw_ref = $wpdb->get_row($wpdb->prepare(
                    "SELECT payload_bruto FROM {$whatsapp_table} WHERE (lead_id = %d OR telefone_normalizado = %s) AND payload_bruto LIKE '%source_id%' ORDER BY id DESC LIMIT 1",
                    $master_id,
                    $master->telefone_normalizado
                ));
                if ($raw_ref && !empty($raw_ref->payload_bruto)) {
                    $p_ref = json_decode($raw_ref->payload_bruto, true);
                    $ad_source = $p_ref['referral']['source_id'] ?? ($p_ref['entry'][0]['changes'][0]['value']['messages'][0]['referral']['source_id'] ?? '');
                    if (!empty($ad_source) && preg_match('/^[0-9]{8,25}$/', (string) $ad_source)) {
                        $master_updates['ad_id'] = sanitize_text_field($ad_source);
                    }
                }
            }

            if (!empty($master_updates)) {
                $master_updates['updated_at'] = current_time('mysql');
                $wpdb->update($leads_table, $master_updates, ['id' => $master_id]);
            }

            $unified_count++;
        }

        if ($cleaned_count > 0) {
            Logger::info('Leads', "Rotina de deduplicação unificou {$cleaned_count} leads duplicados em {$unified_count} contatos únicos.");
        }

        return ['unified' => $unified_count, 'cleaned' => $cleaned_count];
    }

    /**
     * Repara imediatamente qualquer lead de Google Ads / Elementor / Planilha
     * que tenha recebido conversation_id indevido
     */
    public static function repair_misclassified_leads() {
        global $wpdb;
        $leads_table    = DbSchema::get_leads_table();
        $whatsapp_table = DbSchema::get_whatsapp_table();

        // Limpa conversation_id e whatsapp_status de leads que comprovadamente NÃO são de WhatsApp
        $wpdb->query(
            "UPDATE {$leads_table} 
             SET conversation_id = '', whatsapp_status = NULL 
             WHERE (
                 (formulario_nome IS NOT NULL AND INSTR(LOWER(formulario_nome), 'google') > 0)
                 OR (utm_source IS NOT NULL AND LOWER(utm_source) IN ('google', 'google_ads', 'gads', 'demanda-mkt', 'online-19-10-26', 'google_lead_form'))
                 OR (gclid IS NOT NULL AND TRIM(gclid) != '')
                 OR (gad_source IS NOT NULL AND TRIM(gad_source) != '')
                 OR (leadid IS NOT NULL AND TRIM(leadid) != '' AND (formulario_nome IS NULL OR INSTR(LOWER(formulario_nome), 'whatsapp') = 0))
             )
             AND (formulario_nome IS NULL OR INSTR(LOWER(formulario_nome), 'whatsapp') = 0)
             AND id NOT IN (SELECT DISTINCT lead_id FROM {$whatsapp_table} WHERE lead_id IS NOT NULL AND lead_id > 0)"
        );
    }

    /**
     * Enriquece leads recentes com nome genérico ou com hash provisório no ad_id
     */
    public static function enrich_placeholder_leads() {
        global $wpdb;
        $leads_table    = DbSchema::get_leads_table();
        $whatsapp_table = DbSchema::get_whatsapp_table();

        // 1. SÓ limpa ad_id se for hash e pertencer a lead comprovadamente de WhatsApp
        $wpdb->query(
            "UPDATE {$leads_table} 
             SET ad_id = '' 
             WHERE ad_id != '' 
               AND ad_id NOT REGEXP '^[0-9]{8,25}$' 
               AND (formulario_nome LIKE '%WhatsApp%' OR utm_source = 'meta_ads')"
        );

        // 2. Busca até 30 leads recentes com nome genérico que tenham mensagens recebidas
        $placeholders = $wpdb->get_results(
            "SELECT id, telefone_normalizado, nome 
             FROM {$leads_table} 
             WHERE (nome = 'Lead WhatsApp (Meta Ads)' OR nome = 'Sem nome' OR nome LIKE 'Lead WhatsApp%')
               AND telefone_normalizado != ''
             ORDER BY id DESC LIMIT 30"
        );

        if (!empty($placeholders)) {
            foreach ($placeholders as $lead) {
                // Tenta achar nome no perfil de wp_li_whatsapp_messages
                $raw_msg = $wpdb->get_row($wpdb->prepare(
                    "SELECT payload_bruto FROM {$whatsapp_table} WHERE (lead_id = %d OR telefone_normalizado = %s) AND payload_bruto LIKE '%profile%' ORDER BY id DESC LIMIT 1",
                    $lead->id,
                    $lead->telefone_normalizado
                ));

                if ($raw_msg && !empty($raw_msg->payload_bruto)) {
                    $p_arr = json_decode($raw_msg->payload_bruto, true);
                    $contacts = $p_arr['contacts'] ?? ($p_arr['entry'][0]['changes'][0]['value']['contacts'] ?? []);
                    if (!empty($contacts[0]['profile']['name'])) {
                        $real_profile_name = sanitize_text_field($contacts[0]['profile']['name']);
                        if (!empty($real_profile_name)) {
                            $wpdb->update($leads_table, [
                                'nome'       => $real_profile_name,
                                'updated_at' => current_time('mysql'),
                            ], ['id' => $lead->id]);
                        }
                    }
                }
            }
        }
    }
}
