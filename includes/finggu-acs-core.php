<?php
/**
 * Finggu ACS Core — v2.1.2
 * Supports both Grok and Gemini. Simple pipeline: topic → AI → wp_insert_post
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// ── Logging ───────────────────────────────────────────────────────────────────

if ( ! function_exists( 'finggu_acs_log' ) ) {
    function finggu_acs_log( $msg ) {
        $log   = get_option( 'finggu_acs_log', array() );
        $log[] = date( 'Y-m-d H:i:s' ) . ' ' . $msg;
        if ( count( $log ) > 150 ) $log = array_slice( $log, -150 );
        update_option( 'finggu_acs_log', $log, false );
        if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) error_log( '[Finggu-ACS] ' . $msg );
    }
}

// ── Cron ──────────────────────────────────────────────────────────────────────

if ( ! function_exists( 'finggu_acs_schedule_cron' ) ) {
    function finggu_acs_schedule_cron() {
        if ( ! wp_next_scheduled( 'finggu_acs_cron' ) ) {
            wp_schedule_event( time(), 'finggu_acs_3h', 'finggu_acs_cron' );
        }
    }
}

add_filter( 'cron_schedules', 'finggu_acs_add_schedules' );
if ( ! function_exists( 'finggu_acs_add_schedules' ) ) {
    function finggu_acs_add_schedules( $s ) {
        $s['finggu_acs_3h']  = array( 'interval' => 3 * HOUR_IN_SECONDS,    'display' => 'Every 3 Hours (Finggu ACS)' );
        $s['finggu_acs_30m'] = array( 'interval' => 30 * MINUTE_IN_SECONDS, 'display' => 'Every 30 Min (Finggu ACS)' );
        return $s;
    }
}

add_action( 'finggu_acs_cron', 'finggu_acs_run' );

// ── Main runner ───────────────────────────────────────────────────────────────

if ( ! function_exists( 'finggu_acs_run' ) ) {
    function finggu_acs_run() {
        finggu_acs_log( '=== RUN START ===' );

        $opts     = get_option( 'finggu_acs_options', array() );
        $topic_source = isset( $opts['topic_source'] ) ? $opts['topic_source'] : 'manual';
        $topic    = isset( $opts['topic'] ) ? sanitize_text_field( $opts['topic'] ) : '';

        // Auto Scout for Trends if enabled
        if ( 'auto' === $topic_source ) {
            $trend = finggu_acs_fetch_trending_topic();
            if ( $trend ) {
                $topic = $trend;
                finggu_acs_log( "Scouted Trending Topic: {$topic}" );
            }
        }

        $provider = isset( $opts['provider'] ) ? sanitize_key( $opts['provider'] ) : 'gemini';
        $grok_key = isset( $opts['grok_key'] ) ? sanitize_text_field( $opts['grok_key'] ) : '';
        $gem_key  = isset( $opts['gem_key'] ) ? sanitize_text_field( $opts['gem_key'] ) : '';
        $or_key   = isset( $opts['or_key'] ) ? sanitize_text_field( $opts['or_key'] ) : '';
        $or_model = isset( $opts['or_model'] ) ? sanitize_text_field( $opts['or_model'] ) : 'stepfun/step-3.5-flash:free';

        if ( empty( $topic ) ) { finggu_acs_log( 'STOP: no topic set' ); return; }

        finggu_acs_log( "Topic: {$topic} | Provider: {$provider}" );

        $limit = isset( $opts['daily_limit'] ) ? absint( $opts['daily_limit'] ) : 8;
        $today = finggu_acs_posts_today();
        finggu_acs_log( "Posts today: {$today}/{$limit}" );
        if ( $today >= $limit ) { finggu_acs_log( 'STOP: daily limit reached' ); return; }

        finggu_acs_log( 'Calling AI...' );

        if ( 'grok' === $provider ) {
            if ( empty( $grok_key ) ) { finggu_acs_log( 'STOP: no Grok key' ); return; }
            $result = finggu_acs_call_grok( $grok_key, $topic );
        } elseif ( 'openrouter' === $provider ) {
            if ( empty( $or_key ) ) { finggu_acs_log( 'STOP: no OpenRouter key' ); return; }
            $result = finggu_acs_call_openrouter( $or_key, $or_model, $topic );
        } else {
            if ( empty( $gem_key ) ) { finggu_acs_log( 'STOP: no Gemini key' ); return; }
            $result = finggu_acs_call_gemini( $gem_key, $topic );

            // Fallback to OpenRouter if Gemini is rate-limited (429)
            if ( is_wp_error( $result ) && 'gem_429' === $result->get_error_code() ) {
                if ( ! empty( $or_key ) ) {
                    finggu_acs_log( '⚠️ Gemini rate limited. Attempting OpenRouter Fallback...' );
                    $result = finggu_acs_call_openrouter( $or_key, $or_model, $topic );
                }
            }
        }

        if ( is_wp_error( $result ) ) {
            finggu_acs_log( 'AI ERROR: ' . $result->get_error_message() );
            return;
        }

        finggu_acs_log( 'AI responded. Title: ' . ( isset($result['title']) ? $result['title'] : '?' ) );

        $author = isset( $opts['author'] ) ? absint( $opts['author'] ) : 1;
        if ( $author < 1 ) {
            $admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
            $author = ! empty( $admins ) ? (int) $admins[0] : 1;
        }

        $post_id = wp_insert_post( array(
            'post_title'   => sanitize_text_field( $result['title'] ),
            'post_content' => finggu_acs_build_html( $result ),
            'post_status'  => isset( $opts['status'] ) ? sanitize_key( $opts['status'] ) : 'publish',
            'post_author'  => $author,
            'post_type'    => 'post',
        ), true );

        if ( is_wp_error( $post_id ) ) {
            finggu_acs_log( 'INSERT ERROR: ' . $post_id->get_error_message() );
            return;
        }

        // SEO Meta (Yoast compatible)
        if ( ! empty( $result['meta_description'] ) ) {
            update_post_meta( $post_id, '_yoast_wpseo_metadesc', sanitize_text_field( $result['meta_description'] ) );
            update_post_meta( $post_id, '_finggu_acs_meta_desc', sanitize_text_field( $result['meta_description'] ) );
        }

        update_post_meta( $post_id, '_finggu_acs', '1' );

        // 1. Set Category to 'Blogs'
        $cat_id = get_cat_ID( 'Blogs' );
        if ( ! $cat_id ) {
            $cat_id = wp_create_category( 'Blogs' );
        }
        if ( ! is_wp_error( $cat_id ) ) {
            wp_set_post_categories( $post_id, array( $cat_id ) );
        }

        // 2. Set Tags from keywords
        if ( ! empty( $result['keywords'] ) ) {
            wp_set_post_tags( $post_id, $result['keywords'], true );
        }

        // 3. Add Image (Sideload from LoremFlickr for relevance)
        if ( ! empty( $result['image_keyword'] ) ) {
            $img_url  = 'https://loremflickr.com/1200/800/' . urlencode( sanitize_text_field( $result['image_keyword'] ) );
            require_once( ABSPATH . 'wp-admin/includes/media.php' );
            require_once( ABSPATH . 'wp-admin/includes/file.php' );
            require_once( ABSPATH . 'wp-admin/includes/image.php' );
            
            // Sideload as Featured Image
            $img_id = media_sideload_image( $img_url, $post_id, $result['title'], 'id' );
            if ( ! is_wp_error( $img_id ) ) {
                set_post_thumbnail( $post_id, $img_id );
                finggu_acs_log( "Image sideloaded and set as featured." );
            } else {
                finggu_acs_log( "Image sideload failed: " . $img_id->get_error_message() );
            }
        }

        finggu_acs_log( "=== SUCCESS: post ID {$post_id} published ===" );
    }
}

// ── Prompt (shared) ───────────────────────────────────────────────────────────

if ( ! function_exists( 'finggu_acs_prompt' ) ) {
    function finggu_acs_prompt( $topic ) {
        $t = addslashes( sanitize_text_field( $topic ) );
        return 'Write an authoritative blog post. Topic: "' . $t . '"

Strategy (AI SEO & Trends):
- Research and use the latest trends related to this topic from X (Twitter), Reddit, and GitHub. 
- Answer common "How-to" and "What-is" questions (AnswerThePublic style).
- Structure for "AI Extractability": Provide a 50-word "Direct Answer" block at the start.
- Include a "Comparison Table" or "Pros/Cons" list in Markdown format.

Return ONLY valid JSON:
{
  "title": "SEO Optimized Title",
  "meta_description": "Compelling 150-160 character meta description.",
  "direct_answer": "50-word direct answer for search snippets.",
  "keywords": ["tag1", "tag2", "tag3"],
  "image_keyword": "relevant photo keyword",
  "sections": [
    { "heading": "H2 Heading", "body": "Paragraphs here..." },
    { "heading": "Another Heading", "body": "Include a markdown table here if relevant." }
  ],
  "faqs": [
    { "q": "Question?", "a": "Direct answer." }
  ],
  "schema": "{\"@context\":\"https://schema.org\",\"@type\":\"FAQPage\",...}"
}';
    }
}

// ── OpenRouter API ───────────────────────────────────────────────────────────

if ( ! function_exists( 'finggu_acs_call_openrouter' ) ) {
    function finggu_acs_call_openrouter( $api_key, $model, $topic ) {
        $fallbacks = array( 
            $model, 
            'stepfun/step-3.5-flash:free', 
            'qwen/qwen2.5-72b-instruct:free', 
            'nvidia/nemotron-3-super-120b-a12b:free',
            'arcee-ai/trinity-large-preview:free'
        );
        $fallbacks = array_unique( array_filter( $fallbacks ) );

        foreach ( $fallbacks as $m ) {
            finggu_acs_log( "Calling OpenRouter [Model: {$m}]..." );

            $response = wp_remote_post( 'https://openrouter.ai/api/v1/chat/completions', array(
                'timeout' => 90,
                'headers' => array(
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $api_key,
                    'HTTP-Referer'  => home_url(),
                    'X-Title'       => 'Finggu ACS',
                ),
                'body' => wp_json_encode( array(
                    'model'    => $m,
                    'messages' => array( array( 'role' => 'user', 'content' => finggu_acs_prompt( $topic ) ) ),
                    'temperature' => 0.7,
                ) ),
            ) );

            $code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

            if ( $code === 429 || $code === 404 || $code === 402 || $code === 503 ) {
                finggu_acs_log( "OpenRouter {$m} failed ({$code}), trying next fallback..." );
                continue;
            }

            return finggu_acs_parse_response( $response, 'OpenRouter' );
        }

        return new WP_Error( 'or_fail', 'All OpenRouter free models failed or were rate-limited.' );
    }
}

// ── Grok API ──────────────────────────────────────────────────────────────────

if ( ! function_exists( 'finggu_acs_call_grok' ) ) {
    function finggu_acs_call_grok( $api_key, $topic ) {
        $response = wp_remote_post( 'https://api.x.ai/v1/chat/completions', array(
            'timeout' => 60,
            'headers' => array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
            ),
            'body' => wp_json_encode( array(
                'model'       => 'grok-3-mini',
                'max_tokens'  => 3000,
                'temperature' => 0.7,
                'messages'    => array( array( 'role' => 'user', 'content' => finggu_acs_prompt( $topic ) ) ),
            ) ),
        ) );

        return finggu_acs_parse_response( $response, 'Grok' );
    }
}

// ── Gemini API ────────────────────────────────────────────────────────────────

if ( ! function_exists( 'finggu_acs_call_gemini' ) ) {
    function finggu_acs_call_gemini( $api_key, $topic ) {
        $models = array(
            'gemini-2.0-flash',
            'gemini-1.5-pro',
            'gemini-1.5-flash-latest',
            'gemini-1.5-flash'
        );

        foreach ( $models as $model ) {
            finggu_acs_log( "Trying Gemini model: {$model}" );

            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent?key=' . rawurlencode( $api_key );

            $response = wp_remote_post( $url, array(
                'timeout' => 60,
                'headers' => array( 'Content-Type' => 'application/json' ),
                'body'    => wp_json_encode( array(
                    'contents'         => array( array( 'parts' => array( array( 'text' => finggu_acs_prompt( $topic ) ) ) ) ),
                    'generationConfig' => array( 'temperature' => 0.7, 'maxOutputTokens' => 3000 ),
                ) ),
            ) );

            $code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

            if ( 404 === $code || 400 === $code ) {
                $body = is_wp_error( $response ) ? '' : wp_remote_retrieve_body( $response );
                finggu_acs_log( "Model {$model} not available ({$code}), trying next. Body: " . substr($body, 0, 100) );
                continue;
            }

            if ( 429 === $code ) {
                return new WP_Error( 'gem_429', 'Gemini rate limited (429). Switch to OpenRouter or wait for quota reset.' );
            }

            if ( 200 !== $code ) {
                $body = is_wp_error( $response ) ? '' : wp_remote_retrieve_body( $response );
                $err  = json_decode( $body, true );
                $msg  = isset($err['error']['message']) ? $err['error']['message'] : substr( $body, 0, 150 );
                return new WP_Error( 'gem_http', "Gemini HTTP {$code}: {$msg}" );
            }

            $body = wp_remote_retrieve_body( $response );
            $data = json_decode( $body, true );

            $text = isset($data['candidates'][0]['content']['parts'][0]['text']) ? $data['candidates'][0]['content']['parts'][0]['text'] : '';

            if ( empty( $text ) ) {
                $finish_reason = isset($data['candidates'][0]['finishReason']) ? $data['candidates'][0]['finishReason'] : 'UNKNOWN';
                finggu_acs_log( "Gemini blocked or empty (Reason: {$finish_reason}). Content might be flagged. Trying next model if available..." );
                continue;
            }

            finggu_acs_log( "Gemini {$model} OK. Snippet: " . substr( $text, 0, 80 ) );
            update_option( 'finggu_acs_gemini_model', $model );

            return finggu_acs_decode_json( $text, $topic );
        }

        return new WP_Error( 'gem_nomodel', 'No Gemini model responded correctly. Check your API key or safety settings.' );
    }
}

// ── Shared JSON decoder ───────────────────────────────────────────────────────

if ( ! function_exists( 'finggu_acs_parse_response' ) ) {
    function finggu_acs_parse_response( $response, $label ) {
        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'connect', $label . ' connection failed: ' . $response->get_error_message() );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );
        finggu_acs_log( "{$label} HTTP {$code}, length: " . strlen( $body ) );

        if ( 200 !== $code ) {
            $err = json_decode( $body, true );
            $msg = isset($err['error']['message']) ? $err['error']['message'] : substr( $body, 0, 200 );
            return new WP_Error( 'http', "HTTP {$code}: {$msg}" );
        }

        $data = json_decode( $body, true );
        $text = isset($data['choices'][0]['message']['content']) ? $data['choices'][0]['message']['content'] : '';

        if ( empty( $text ) ) {
            return new WP_Error( 'empty', $label . ' returned empty content.' );
        }

        finggu_acs_log( "Raw snippet: " . substr( $text, 0, 100 ) );
        return finggu_acs_decode_json( $text, '' );
    }
}

if ( ! function_exists( 'finggu_acs_decode_json' ) ) {
    function finggu_acs_decode_json( $text, $fallback_title ) {
        $clean = preg_replace( '/^```(?:json)?\s*/i', '', trim( $text ) );
        $clean = preg_replace( '/\s*```$/m', '', $clean );
        if ( preg_match( '/\{[\s\S]+\}/m', $clean, $m ) ) $clean = $m[0];

        $parsed = json_decode( $clean, true );

        if ( json_last_error() !== JSON_ERROR_NONE || empty( $parsed['title'] ) ) {
            finggu_acs_log( 'JSON parse failed (' . json_last_error_msg() . ') — using raw text as body.' );
            return array(
                'title'    => $fallback_title ? $fallback_title : 'New Post',
                'sections' => array( array( 'heading' => '', 'body' => $text ) ),
                'faqs'     => array(),
            );
        }

        return $parsed;
    }
}

// ── HTML builder ──────────────────────────────────────────────────────────────

if ( ! function_exists( 'finggu_acs_build_html' ) ) {
    function finggu_acs_build_html( $data ) {
        $html = '';

        // 1. Direct Answer Block (AI Snippet optimization)
        if ( ! empty( $data['direct_answer'] ) ) {
            $html .= '<div class="acs-direct-answer" style="background:#f9f9f9;border-left:4px solid #10b981;padding:20px;margin-bottom:30px;font-size:1.1em;border-radius:0 8px 8px 0;">';
            $html .= '<strong style="color:#059669">Quick Summary:</strong> ' . esc_html( $data['direct_answer'] );
            $html .= '</div>' . "\n";
        }

        // Add placeholder for featured image if sideloading into content (optional)
        // But we are setting it as a real WP Featured Image now.

        // 2. Sections
        $sections = isset($data['sections']) ? $data['sections'] : array();
        foreach ( $sections as $s ) {
            if ( ! empty( $s['heading'] ) ) $html .= '<h2>' . esc_html( $s['heading'] ) . '</h2>' . "\n";
            $body = wp_kses_post( isset($s['body']) ? $s['body'] : '' );
            
            // Handle markdown tables if present
            if ( strpos( $body, '|' ) !== false && strpos( $body, '---' ) !== false ) {
                // Very basic markdown table to HTML converter
                $lines = explode( "\n", $body );
                $in_table = false;
                $new_body = '';
                foreach ( $lines as $line ) {
                    if ( preg_match( '/^\|(.+)\|$/', trim($line) ) ) {
                        if ( ! $in_table ) { $new_body .= '<table class="wp-block-table"><tbody>'; $in_table = true; }
                        if ( strpos( $line, '---' ) === false ) {
                            $cells = explode( '|', trim( $line, '| ' ) );
                            $new_body .= '<tr>' . implode( '', array_map( function($c){ return '<td>'.trim($c).'</td>'; }, $cells ) ) . '</tr>';
                        }
                    } else {
                        if ( $in_table ) { $new_body .= '</tbody></table>'; $in_table = false; }
                        $new_body .= $line . "\n";
                    }
                }
                if ( $in_table ) $new_body .= '</tbody></table>';
                $body = $new_body;
            }

            if ( ! preg_match( '/<(p|h[2-6]|ul|ol|table)/i', $body ) ) {
                $parts = array_filter( array_map( 'trim', preg_split( '/\n{2,}/', $body ) ) );
                $temp_body  = '';
                foreach ( $parts as $p ) {
                    if ( $p ) $temp_body .= '<p>' . $p . '</p>';
                }
                $body = $temp_body;
            }
            if ( empty( $body ) ) $body = '<p>' . wp_kses_post( isset($s['body']) ? $s['body'] : '' ) . '</p>';
            $html .= $body . "\n";
        }

        // 3. FAQs
        if ( ! empty( $data['faqs'] ) ) {
            $html .= '<h2 class="acs-faq-title">Frequently Asked Questions</h2>' . "\n";
            foreach ( $data['faqs'] as $faq ) {
                $q = isset($faq['q']) ? sanitize_text_field( $faq['q'] ) : '';
                $a = isset($faq['a']) ? wp_kses_post( $faq['a'] ) : '';
                if ( $q && $a ) $html .= '<h3 class="acs-faq-q">' . esc_html( $q ) . '</h3><p class="acs-faq-a">' . $a . '</p>' . "\n";
            }
        }

        // 4. Schema Markup (JSON-LD)
        if ( ! empty( $data['schema'] ) ) {
            $schema = $data['schema'];
            // If it's an array/object, encode it; if it's already a string, use it.
            if ( ! is_string( $schema ) ) $schema = wp_json_encode( $schema );
            $html .= '<script type="application/ld+json">' . $schema . '</script>' . "\n";
        }

        return $html;
    }
}

// ── Trending Topic Scout ───────────────────────────────────────────────────────

if ( ! function_exists( 'finggu_acs_fetch_trending_topic' ) ) {
    function finggu_acs_fetch_trending_topic() {
        // Source 1: Reddit r/technology Top
        $response = wp_remote_get( 'https://www.reddit.com/r/technology/top.json?limit=10&t=day', array(
            'user-agent' => 'FingguACS/1.0 (WordPress Plugin; trending scout)'
        ) );

        if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
            $data = json_decode( wp_remote_retrieve_body( $response ), true );
            $posts = isset($data['data']['children']) ? $data['data']['children'] : array();
            if ( ! empty( $posts ) ) {
                shuffle( $posts ); // Pick a random trending post
                return $posts[0]['data']['title'];
            }
        }

        // Source 2: GitHub Trending (Scraping title)
        $response = wp_remote_get( 'https://github.com/trending', array( 'timeout' => 15 ) );
        if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
            $body = wp_remote_retrieve_body( $response );
            if ( preg_match_all( '/<h2 class="h3 lh-condensed">.*?<a.*?>(.*?)<\/a>/s', $body, $m ) ) {
                $repos = array_map( 'trim', $m[1] );
                $repos = array_map( function($r){ return str_replace( "\n", '', strip_tags($r) ); }, $repos );
                shuffle( $repos );
                return 'Trending GitHub Repository: ' . $repos[0];
            }
        }

        // Source 3: Google Intelligence (AnswerThePublic style - Real search questions)
        $seeds = array( 'how to ', 'what is ', 'best way to ', 'why ', 'latest ', 'trending ' );
        $topics = array( 'programming', 'it industry', 'web development', 'ai technology', 'cloud computing' );
        shuffle( $seeds ); shuffle( $topics );
        $query = $seeds[0] . $topics[0];
        
        $response = wp_remote_get( 'https://suggestqueries.google.com/complete/search?client=firefox&q=' . urlencode( $query ) );
        if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
            $data = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( ! empty( $data[1] ) ) {
                shuffle( $data[1] );
                return $data[1][0];
            }
        }

        return ''; // Fallback to manual topic
    }
}

// ── Posts today counter ───────────────────────────────────────────────────────

if ( ! function_exists( 'finggu_acs_posts_today' ) ) {
    function finggu_acs_posts_today() {
        return count( get_posts( array(
            'post_type'      => 'post',
            'post_status'    => array( 'publish', 'draft', 'pending' ),
            'date_query'     => array( array( 'after' => 'today midnight', 'inclusive' => true ) ),
            'meta_key'       => '_finggu_acs',
            'meta_value'     => '1',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ) ) );
    }
}
