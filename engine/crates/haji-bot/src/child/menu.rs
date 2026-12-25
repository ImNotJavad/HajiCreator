use std::collections::BTreeMap;

use haji_domain::models::BotNode;
use haji_domain::telegram::Keyboards;
use serde_json::{json, Value};

pub fn build_reply_keyboard(nodes: &[BotNode], parent_id: Option<i64>) -> String {
    let mut grouped: BTreeMap<i64, Vec<&BotNode>> = BTreeMap::new();
    for n in nodes {
        if n.display_mode == "reply"
            && !matches!(n.node_type.as_str(), "command" | "keyword")
            && n.parent_id == parent_id
        {
            grouped.entry(n.row_order).or_default().push(n);
        }
    }

    let mut rows: Vec<Vec<Value>> = Vec::new();
    for (_row_ord, mut grp) in grouped {
        grp.sort_by_key(|n| (n.col_order, n.id));
        let row: Vec<Value> = grp.into_iter().map(|n| json!({"text": n.title})).collect();
        if !row.is_empty() {
            rows.push(row);
        }
    }

    if parent_id.is_some() {
        rows.push(vec![
            json!({"text": "↪ بازگشت به منوی قبل"}),
            json!({"text": "🏠 منوی اصلی"}),
        ]);
    } else if rows.is_empty() {
        rows.push(vec![json!({"text": "🏠 منوی اصلی"})]);
    }

    Keyboards::reply(rows)
}

pub fn build_inline_children_keyboard(
    nodes: &[BotNode],
    parent_id: Option<i64>,
    back_target_id: Option<i64>,
) -> Option<String> {
    let mut grouped: BTreeMap<i64, Vec<&BotNode>> = BTreeMap::new();
    for n in nodes {
        if n.display_mode == "inline" && n.parent_id == parent_id {
            grouped.entry(n.row_order).or_default().push(n);
        }
    }

    let mut rows: Vec<Vec<Value>> = Vec::new();
    for (_row_ord, mut grp) in grouped {
        grp.sort_by_key(|n| (n.col_order, n.id));
        let row: Vec<Value> = grp
            .into_iter()
            .map(|n| {
                if n.node_type == "url" {
                    if let Some(url) = n.url.as_deref().map(str::trim).filter(|u| {
                        let low = u.to_ascii_lowercase();
                        low.starts_with("https://")
                            || low.starts_with("http://")
                            || low.starts_with("tg://")
                    }) {
                        return json!({"text": n.title, "url": url});
                    }
                }
                json!({"text": n.title, "callback_data": format!("cnode|{}", n.id)})
            })
            .collect();
        if !row.is_empty() {
            rows.push(row);
        }
    }

    if rows.is_empty() {
        return None;
    }

    if parent_id.is_some() {
        let back_arg = back_target_id.map(|id| id.to_string()).unwrap_or_default();
        rows.push(vec![
            json!({"text": "↪ بازگشت", "callback_data": format!("cback|{back_arg}")}),
        ]);
    }

    Some(Keyboards::inline(rows))
}
