use std::cell::RefCell;

use base64::engine::general_purpose::{STANDARD, URL_SAFE_NO_PAD};
use base64::Engine;
use js_sys::{Array, Object, Promise, Reflect, Uint8Array, JSON};
use wasm_bindgen::prelude::*;
use wasm_bindgen_futures::JsFuture;
use web_sys::{
    AbortSignal, CryptoKey, Headers, Request, RequestInit, RequestRedirect, Response, SubtleCrypto,
    WebSocket,
};

const ROUTING_ALGORITHM: &str = "RSA-OAEP";
const RATE_STATUS_OPERATION: u32 = 136;

thread_local! {
    static ROUTING_GATEWAY: RefCell<Option<(String, String, CryptoKey)>> = const { RefCell::new(None) };
}

#[wasm_bindgen]
extern "C" {
    #[wasm_bindgen(catch, js_namespace = globalThis, js_name = fetch)]
    fn browser_fetch(request: &Request) -> Result<Promise, JsValue>;
}

#[wasm_bindgen]
pub async fn fetch_request(url: &str, init: &RequestInit) -> Result<Response, JsValue> {
    let request = Request::new_with_str_and_init(url, init)?;
    JsFuture::from(browser_fetch(&request)?).await?.dyn_into()
}

#[wasm_bindgen]
pub fn open_socket(url: &str) -> Result<WebSocket, JsValue> {
    WebSocket::new(url)
}

#[wasm_bindgen]
pub fn close_socket(socket: &WebSocket) -> Result<(), JsValue> {
    socket.close()
}

#[wasm_bindgen]
pub fn send_socket_text(socket: &WebSocket, message: &str) -> Result<(), JsValue> {
    socket.send_with_str(message)
}

#[wasm_bindgen]
pub struct PanelResponse {
    status: u16,
    data: JsValue,
    from_gateway: bool,
}

#[wasm_bindgen]
impl PanelResponse {
    #[wasm_bindgen(getter)]
    pub fn status(&self) -> u16 {
        self.status
    }

    #[wasm_bindgen(getter)]
    pub fn data(&self) -> JsValue {
        self.data.clone()
    }

    #[wasm_bindgen(getter, js_name = fromGateway)]
    pub fn from_gateway(&self) -> bool {
        self.from_gateway
    }
}

#[wasm_bindgen]
pub async fn rate_status(
    base: &str,
    authorization: &str,
    language: &str,
    signal: Option<AbortSignal>,
) -> Result<PanelResponse, JsValue> {
    if authorization.trim().is_empty() {
        return Err(js_sys::Error::new("登录后才能查询限速积分").into());
    }
    panel_request(
        base,
        RATE_STATUS_OPERATION,
        Object::new().into(),
        authorization,
        language,
        signal,
    )
    .await
}

#[wasm_bindgen]
pub async fn panel_request(
    base: &str,
    operation: u32,
    envelope: JsValue,
    authorization: &str,
    language: &str,
    signal: Option<AbortSignal>,
) -> Result<PanelResponse, JsValue> {
    let crypto = web_sys::window()
        .ok_or_else(|| js_sys::Error::new("Browser window unavailable"))?
        .crypto()?
        .subtle();
    let (gateway, key) = routing_gateway(&crypto, base, signal.as_ref()).await?;
    let plaintext = operation.to_string();
    let ciphertext = JsFuture::from(crypto.encrypt_with_str_and_u8_array(
        ROUTING_ALGORITHM,
        &key,
        plaintext.as_bytes(),
    )?)
    .await?;
    let route = URL_SAFE_NO_PAD.encode(Uint8Array::new(&ciphertext).to_vec());

    let headers = Headers::new()?;
    headers.set("Accept", "application/msgpack, application/json;q=0.9")?;
    headers.set("Content-Type", "application/json")?;
    headers.set("Content-Language", language)?;
    if !authorization.is_empty() {
        headers.set("Authorization", authorization)?;
    }
    let init = RequestInit::new();
    init.set_method("POST");
    init.set_redirect(RequestRedirect::Error);
    init.set_headers_headers(&headers);
    init.set_body(&JsValue::from(JSON::stringify(&envelope)?));
    init.set_signal(signal.as_ref());
    let response = fetch_request(&format!("{gateway}/{route}"), &init).await?;
    let from_gateway = check_gateway_response(&response)?;
    let status = response.status();
    let data = read_panel_payload(&response).await?;
    Ok(PanelResponse {
        status,
        data,
        from_gateway,
    })
}

async fn routing_gateway(
    crypto: &SubtleCrypto,
    base: &str,
    signal: Option<&AbortSignal>,
) -> Result<(String, CryptoKey), JsValue> {
    let existing = ROUTING_GATEWAY.with(|slot| {
        slot.borrow()
            .as_ref()
            .filter(|(url, _, _)| url == base)
            .map(|(_, gateway, key)| (gateway.clone(), key.clone()))
    });
    if let Some(pair) = existing {
        return Ok(pair);
    }

    let root = base.trim_end_matches('/');
    let mut gateway = format!("{root}/-/channel");
    let mut response = fetch_routing_key(&gateway, signal).await?;
    let missing = matches!(response.status(), 404 | 405)
        && response.headers().get("cf-mitigated")?.as_deref() != Some("challenge")
        && response.headers().get("X-Theme-Transport")?.as_deref() != Some("1");
    if missing {
        // Compatibility with the previous plugin. Only the key lookup is retried.
        gateway = format!("{root}/api/v1/t");
        response = fetch_routing_key(&gateway, signal).await?;
    }
    check_gateway_response(&response)?;
    if !response.ok() {
        return Err(transport_error(
            "gateway_error",
            "无法获取通信密钥，请稍后重试。",
        ));
    }
    let payload = JsFuture::from(response.json()?)
        .await
        .map_err(|_| transport_error("gateway_error", "通信网关返回了无效的公钥响应。"))?;
    let public_key = Reflect::get(&payload, &JsValue::from_str("public_key"))?
        .as_string()
        .ok_or_else(|| js_sys::Error::new("服务端公钥格式无效。"))?;
    let der = STANDARD
        .decode(public_key)
        .map_err(|_| js_sys::Error::new("服务端公钥格式无效。"))?;

    let algorithm = Object::new();
    Reflect::set(&algorithm, &"name".into(), &ROUTING_ALGORITHM.into())?;
    // Match OpenSSL's OAEP digest on PHP versions before the digest argument was added.
    Reflect::set(&algorithm, &"hash".into(), &"SHA-1".into())?;
    let usages = Array::of1(&"encrypt".into());
    let key_bytes = Uint8Array::from(der.as_slice());
    let key: CryptoKey = JsFuture::from(
        crypto.import_key_with_object("spki", &key_bytes, &algorithm, false, &usages)?,
    )
    .await?
    .dyn_into()?;
    ROUTING_GATEWAY.with(|slot| slot.replace(Some((base.to_owned(), gateway.clone(), key.clone()))));
    Ok((gateway, key))
}

async fn fetch_routing_key(gateway: &str, signal: Option<&AbortSignal>) -> Result<Response, JsValue> {
    let init = RequestInit::new();
    init.set_redirect(RequestRedirect::Error);
    init.set_signal(signal);
    fetch_request(&format!("{gateway}/key"), &init).await
}

fn check_gateway_response(response: &Response) -> Result<bool, JsValue> {
    let headers = response.headers();
    if headers.get("cf-mitigated")?.as_deref() == Some("challenge") {
        return Err(transport_error(
            "blocked",
            "连接被站点安全验证拦截。请刷新页面并完成验证后重试。",
        ));
    }
    let from_gateway = headers.get("X-Theme-Transport")?.as_deref() == Some("1");
    let status = response.status();
    if !from_gateway && matches!(status, 404 | 405) {
        return Err(transport_error(
            "gateway_missing",
            "暂时无法连接账户服务。",
        ));
    }
    let content_type = headers.get("Content-Type")?.unwrap_or_default();
    if status >= 500
        || (!from_gateway && matches!(status, 401 | 403))
        || content_type.to_ascii_lowercase().contains("text/html")
    {
        return Err(transport_error(
            "gateway_error",
            "通信网关暂时不可用，请稍后重试。",
        ));
    }
    Ok(from_gateway)
}

fn transport_error(code: &str, message: &str) -> JsValue {
    let error = js_sys::Error::new(message);
    let _ = Reflect::set(&error, &"transportCode".into(), &code.into());
    error.into()
}

async fn read_panel_payload(response: &Response) -> Result<JsValue, JsValue> {
    if matches!(response.status(), 204 | 304) {
        return Ok(JsValue::UNDEFINED);
    }
    let content_type = response.headers().get("Content-Type")?.unwrap_or_default();
    let buffer = JsFuture::from(response.array_buffer()?).await?;
    let bytes = Uint8Array::new(&buffer).to_vec();
    if bytes.is_empty() {
        return Ok(JsValue::UNDEFINED);
    }
    if content_type.contains("msgpack") {
        let value: serde_json::Value = rmp_serde::from_slice(&bytes)
            .map_err(|_| js_sys::Error::new("MessagePack 响应格式无效。"))?;
        return JSON::parse(&value.to_string());
    }
    if let Ok(text) = std::str::from_utf8(&bytes) {
        if let Ok(value) = JSON::parse(text.trim_start_matches('\u{feff}')) {
            return Ok(value);
        }
    }
    Ok(buffer)
}
