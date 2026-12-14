/*!
 * 留言板 · JSONBin 存储
 * 这里使用的是一把受限 Access Key：只开了 bins 读取 / 更新权限，
 * 没有新建、删除等其他权限，可在 JSONBin 控制台的 API Keys 页面随时吊销。
 */
(function () {
    "use strict";

    var CONFIG = {
        binId: "6b1c9b5575de94618d548835",
        accessKey: "$2a$10$MCdDJmvA4RPp0XOaHeyoeO6A6Fch5rv9KcDQaydnv4KxJ1.XgFOh6",
        api: "https://api.jsonbin.io/v3/b"
    };

    var LIMIT = 280;
    var NAME_LIMIT = 16;
    var MAX_NOTES = 300;
    var TILTS = [-1.1, -0.4, 0.5, 1.2, 0];
    // 置顶卡片保持蓝色；其他留言按 id 取更有辨识度的渐变背景。
    var PALETTE = [
        { bg: "linear-gradient(135deg, #ffd280, #ffe9a8)", av: "#9a6b10", tape: "rgba(214, 164, 58, .55)" },
        { bg: "linear-gradient(135deg, #9fd8ff, #cfeaff)", av: "#2f83a8", tape: "rgba(74, 163, 199, .55)" },
        { bg: "linear-gradient(135deg, #a8eac0, #d6f6df)", av: "#2f9b76", tape: "rgba(47, 155, 118, .55)" },
        { bg: "linear-gradient(135deg, #ffb3c8, #ffd6e2)", av: "#c45a76", tape: "rgba(196, 90, 118, .55)" },
        { bg: "linear-gradient(135deg, #cbb6ff, #e6dcff)", av: "#7a5cc4", tape: "rgba(122, 92, 196, .55)" },
        { bg: "linear-gradient(135deg, #ffc09a, #ffdec5)", av: "#c26a3a", tape: "rgba(194, 106, 58, .55)" },
        { bg: "linear-gradient(135deg, #abc9ff, #d8e5ff)", av: "#4a63c8", tape: "rgba(74, 99, 200, .55)" },
        { bg: "linear-gradient(135deg, #e3cda8, #f2e4c8)", av: "#9a7440", tape: "rgba(154, 116, 64, .55)" }
    ];

    var state = {
        messages: [],
        loaded: false,
        error: "",
        newId: null,
        mood: "💬"
    };

    var storedOwn = readLS("gb_own_v1", []);
    var ownIds = new Set(Array.isArray(storedOwn) ? storedOwn : []);
    var lastLoad = 0;
    var toastTimer = null;
    var dialogResolve = null;

    function $(sel, root) { return (root || document).querySelector(sel); }
    function $$(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
    function wait(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }

    function readLS(key, fallback) {
        try {
            var raw = localStorage.getItem(key);
            return raw ? JSON.parse(raw) : fallback;
        } catch (e) {
            return fallback;
        }
    }

    function writeLS(key, value) {
        try {
            localStorage.setItem(key, JSON.stringify(value));
        } catch (e) {
            /* 隐身模式下可能写不进去，忽略即可 */
        }
    }

    function hash(str) {
        var h = 0;
        for (var i = 0; i < str.length; i++) {
            h = (h * 31 + str.charCodeAt(i)) | 0;
        }
        return Math.abs(h);
    }

    function uid() {
        return "m-" + Date.now().toString(36) + "-" + Math.random().toString(36).slice(2, 7);
    }

    function initial(name) {
        var chars = Array.from((name || "").trim());
        return chars.length ? chars[0] : "匿";
    }

    function fullTime(ts) {
        try {
            return new Date(ts).toLocaleString("zh-CN", {
                year: "numeric",
                month: "long",
                day: "numeric",
                hour: "2-digit",
                minute: "2-digit"
            });
        } catch (e) {
            return "";
        }
    }

    function timeAgo(ts) {
        var diff = Date.now() - ts;
        if (!isFinite(diff) || diff < 0) diff = 0;
        if (diff < 60000) return "刚刚";
        if (diff < 3600000) return Math.floor(diff / 60000) + " 分钟前";
        if (diff < 86400000) return Math.floor(diff / 3600000) + " 小时前";
        if (diff < 172800000) return "昨天";
        if (diff < 604800000) return Math.floor(diff / 86400000) + " 天前";
        var d = new Date(ts);
        var prefix = d.getFullYear() === new Date().getFullYear() ? "" : d.getFullYear() + " 年 ";
        return prefix + (d.getMonth() + 1) + " 月 " + d.getDate() + " 日";
    }

    function normalize(record) {
        var list = record && Array.isArray(record.messages) ? record.messages : [];
        return list.filter(function (item) {
            return item && typeof item === "object" && typeof item.text === "string" && item.text.trim() !== "";
        }).map(function (item) {
            return {
                id: String(item.id || ("legacy-" + hash(String(item.text) + String(item.ts)))),
                name: String(item.name || "匿名").slice(0, 40).trim() || "匿名",
                text: String(item.text).slice(0, 600),
                mood: typeof item.mood === "string" ? item.mood.slice(0, 8) : "💬",
                ts: Number(item.ts) || Date.now(),
                pinned: !!item.pinned
            };
        });
    }

    function ordered() {
        return state.messages.slice().sort(function (a, b) {
            if (a.pinned !== b.pinned) return a.pinned ? -1 : 1;
            return b.ts - a.ts;
        });
    }

    function writeCache(list) {
        writeLS("gb_cache_v1", { ts: Date.now(), list: list.slice(0, 150) });
    }

    function readCache() {
        var cached = readLS("gb_cache_v1", null);
        if (!cached || !Array.isArray(cached.list)) return [];
        return normalize({ messages: cached.list });
    }

    async function apiError(response) {
        var detail = "";
        try {
            var data = await response.json();
            detail = data && data.message ? String(data.message) : "";
        } catch (e) {
            /* 响应不是 JSON 时忽略 */
        }
        var message = "存储服务暂时不可用（HTTP " + response.status + "）";
        if (response.status === 401) message = "密钥失效了，请联系站长更新";
        else if (response.status === 402) message = "存储额度用完了";
        else if (response.status === 403) message = "没有权限完成这个操作";
        else if (response.status === 429) message = "请求太频繁，稍后再试";
        var error = new Error(message);
        error.status = response.status;
        error.detail = detail;
        return error;
    }

    async function apiRead() {
        var response = await fetch(CONFIG.api + "/" + CONFIG.binId + "/latest?meta=false", {
            method: "GET",
            headers: { "X-Access-Key": CONFIG.accessKey },
            cache: "no-store"
        });
        if (!response.ok) throw await apiError(response);
        return await response.json();
    }

    async function apiWrite(record) {
        var response = await fetch(CONFIG.api + "/" + CONFIG.binId, {
            method: "PUT",
            headers: {
                "X-Access-Key": CONFIG.accessKey,
                "Content-Type": "application/json"
            },
            body: JSON.stringify(record)
        });
        if (!response.ok) throw await apiError(response);
        var data = await response.json();
        return data && data.record ? data.record : record;
    }

    async function commit(mutator) {
        var lastError = null;
        for (var attempt = 0; attempt < 3; attempt++) {
            try {
                var record = await apiRead();
                var next = mutator(record);
                next.v = (Number(record.v) || 0) + 1;
                var saved = await apiWrite(next);
                var list = normalize(saved);
                writeCache(list);
                return list;
            } catch (error) {
                lastError = error;
                if (error && (error.status === 401 || error.status === 402 || error.status === 403)) break;
                if (attempt < 2) await wait(500 + attempt * 700);
            }
        }
        throw lastError || new Error("写入失败，请稍后再试");
    }

    function setStatus(mode) {
        var dot = $("#statusDot");
        var text = $("#statusText");
        if (!dot || !text) return;
        dot.className = "dot" + (mode === "ok" ? "" : " " + mode);
        text.textContent = mode === "ok" ? "已同步" : mode === "busy" ? "同步中" : "离线";
    }

    function showAlert(message) {
        $("#alertText").textContent = message;
        $("#alert").classList.add("show");
    }

    function hideAlert() {
        $("#alert").classList.remove("show");
    }

    function toast(message, isError) {
        var element = $("#toast");
        element.textContent = message;
        element.classList.toggle("err", !!isError);
        element.classList.add("show");
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { element.classList.remove("show"); }, 2800);
    }

    function renderSkeletons(wall) {
        if (wall.dataset.skeleton === "1") return;
        wall.dataset.skeleton = "1";
        wall.innerHTML = "";
        for (var i = 0; i < 6; i++) {
            var card = document.createElement("div");
            card.className = "note skel";
            card.setAttribute("aria-hidden", "true");
            card.innerHTML = '<div class="skel-head"><span class="skel-av"></span><span class="skel-line w40" style="margin:0;flex:1"></span></div>' +
                '<div class="skel-line"></div><div class="skel-line"></div><div class="skel-line w70"></div>';
            wall.appendChild(card);
        }
    }

    function buildNote(message) {
        var pal = PALETTE[hash(message.id) % PALETTE.length];
        var article = document.createElement("article");
        article.className = "note" + (message.pinned ? " pinned" : "");
        article.style.setProperty("--tilt", (message.pinned ? 0 : TILTS[hash(message.id) % TILTS.length]) + "deg");
        if (!message.pinned) {
            article.style.setProperty("--note-bg", pal.bg);
            article.style.setProperty("--tape", pal.tape);
            article.style.setProperty("--av", pal.av);
        }
        if (message.id === state.newId) article.classList.add("is-new");

        var tape = document.createElement("span");
        tape.className = "tape";
        tape.setAttribute("aria-hidden", "true");
        article.appendChild(tape);

        if (message.pinned) {
            var badge = document.createElement("span");
            badge.className = "badge";
            badge.textContent = "置顶";
            article.appendChild(badge);
        }

        var head = document.createElement("header");
        head.className = "note-head";

        var avatar = document.createElement("span");
        avatar.className = "avatar";
        avatar.setAttribute("aria-hidden", "true");
        avatar.textContent = initial(message.name);
        head.appendChild(avatar);

        var who = document.createElement("div");
        who.className = "who";
        var name = document.createElement("strong");
        name.textContent = message.name;
        var time = document.createElement("time");
        time.dateTime = new Date(message.ts).toISOString();
        time.title = fullTime(message.ts);
        time.textContent = timeAgo(message.ts);
        who.appendChild(name);
        who.appendChild(time);
        head.appendChild(who);

        if (!message.pinned) {
            var mood = document.createElement("span");
            mood.className = "mood";
            mood.setAttribute("aria-hidden", "true");
            mood.textContent = message.mood;
            head.appendChild(mood);
        }

        article.appendChild(head);

        var text = document.createElement("p");
        text.className = "note-text";
        text.textContent = message.text;
        article.appendChild(text);

        if (ownIds.has(message.id) && !message.pinned) {
            var remove = document.createElement("button");
            remove.type = "button";
            remove.className = "del";
            remove.setAttribute("aria-label", "删除这条留言");
            remove.title = "删除这条留言";
            remove.textContent = "×";
            remove.addEventListener("click", function () { removeMessage(message.id); });
            article.appendChild(remove);
        }

        return article;
    }

    function render() {
        var wall = $("#wall");
        var empty = $("#empty");
        var list = ordered();

        $("#count").textContent = list.length;

        if (!state.loaded) {
            renderSkeletons(wall);
            empty.hidden = true;
            return;
        }

        wall.dataset.skeleton = "0";
        wall.innerHTML = "";
        list.forEach(function (message) {
            wall.appendChild(buildNote(message));
        });

        if (list.length === 0) {
            empty.hidden = false;
            if (state.error) {
                $("#emptyTitle").textContent = "暂时连不上留言墙";
                $("#emptyText").textContent = "检查一下网络，或者稍后再来。已经贴出的内容不会丢。";
                $("#emptyAction").textContent = "重新连接";
                $("#emptyAction").dataset.action = "retry";
            } else {
                $("#emptyTitle").textContent = "墙上还空着";
                $("#emptyText").textContent = "第一张纸条，留给你来贴。";
                $("#emptyAction").textContent = "写第一条";
                $("#emptyAction").dataset.action = "write";
            }
        } else {
            empty.hidden = true;
        }
    }

    async function load() {
        setStatus("busy");
        var cached = readCache();
        if (cached.length && !state.loaded) {
            // 先渲染本地缓存，留言立即上墙，无需等远端同步；
            // 后台拉取成功后会用最新数据覆盖。
            state.messages = cached;
            state.loaded = true;
            render();
        }
        try {
            var record = await apiRead();
            state.messages = normalize(record);
            state.error = "";
            state.loaded = true;
            writeCache(state.messages);
            hideAlert();
            setStatus("ok");
        } catch (error) {
            state.error = error.message;
            state.loaded = true;
            setStatus("off");
            showAlert(error.message);
        } finally {
            lastLoad = Date.now();
            render();
        }
    }

    function setSending(sending) {
        var button = $("#sendBtn");
        button.disabled = sending;
        button.innerHTML = sending
            ? '<i class="fas fa-circle-notch fa-spin" aria-hidden="true"></i> 正在贴…'
            : '<i class="fas fa-paper-plane" aria-hidden="true"></i> 贴上墙';
    }

    async function submit(event) {
        event.preventDefault();
        if (state.busy) return;

        var text = $("#message").value.trim();
        var name = $("#name").value.trim().slice(0, NAME_LIMIT);

        if (!text) {
            toast("先写点什么，再贴上去", true);
            $("#message").focus();
            return;
        }

        var message = {
            id: uid(),
            name: name || "匿名",
            text: text.slice(0, LIMIT),
            mood: state.mood,
            ts: Date.now()
        };

        state.busy = true;
        setSending(true);
        setStatus("busy");

        state.messages = [message].concat(state.messages);
        state.newId = message.id;
        render();

        $("#message").value = "";
        updateCounter();
        if (name) writeLS("gb_name_v1", name);

        try {
            var list = await commit(function (record) {
                var current = normalize(record).filter(function (item) { return item.id !== message.id; });
                var merged = current.filter(function (item) { return item.pinned; })
                    .concat([message])
                    .concat(current.filter(function (item) { return !item.pinned; }));
                return { messages: merged.slice(0, MAX_NOTES) };
            });
            state.messages = list;
            ownIds.add(message.id);
            writeLS("gb_own_v1", Array.from(ownIds).slice(-200));
            setStatus("ok");
            toast("贴好了，谢谢你留下的话");
        } catch (error) {
            state.messages = state.messages.filter(function (item) { return item.id !== message.id; });
            if (!$("#message").value.trim()) {
                $("#message").value = text;
                updateCounter();
            }
            setStatus("off");
            toast("没贴上去：" + error.message, true);
        } finally {
            state.busy = false;
            setSending(false);
            render();
            writeCache(state.messages);
        }

        setTimeout(function () {
            if (state.newId === message.id) state.newId = null;
        }, 1400);
    }

    async function removeMessage(id) {
        var target = state.messages.filter(function (item) { return item.id === id; })[0];
        if (!target) return;

        var preview = target.text.slice(0, 36) + (target.text.length > 36 ? "…" : "");
        var confirmed = await ask("删除这条留言？", "「" + preview + "」删除后就找不回来了。");
        if (!confirmed) return;

        var previous = state.messages;
        state.messages = previous.filter(function (item) { return item.id !== id; });
        render();

        try {
            var list = await commit(function (record) {
                return {
                    messages: normalize(record).filter(function (item) { return item.id !== id; })
                };
            });
            state.messages = list;
            ownIds.delete(id);
            writeLS("gb_own_v1", Array.from(ownIds).slice(-200));
            toast("已删除");
        } catch (error) {
            state.messages = previous;
            toast("删除失败：" + error.message, true);
        } finally {
            render();
            writeCache(state.messages);
        }
    }

    function ask(title, body) {
        var dialog = $("#confirm");
        if (!dialog || typeof dialog.showModal !== "function") {
            return Promise.resolve(window.confirm(title + "\n" + body));
        }
        $("#confirmTitle").textContent = title;
        $("#confirmBody").textContent = body;
        dialog.returnValue = "";
        dialog.showModal();
        return new Promise(function (resolve) { dialogResolve = resolve; });
    }

    function bindDialog() {
        var dialog = $("#confirm");
        $("#confirmCancel").addEventListener("click", function () { dialog.close("cancel"); });
        $("#confirmOk").addEventListener("click", function () { dialog.close("ok"); });
        dialog.addEventListener("close", function () {
            var confirmed = dialog.returnValue === "ok";
            dialog.returnValue = "";
            if (dialogResolve) {
                var resolve = dialogResolve;
                dialogResolve = null;
                resolve(confirmed);
            }
        });
    }

    function updateCounter() {
        var length = $("#message").value.length;
        $("#counter").textContent = length;
        $("#counterWrap").classList.toggle("warn", length > LIMIT - 20);
    }

    function bindMoods() {
        $$(".mood-btn").forEach(function (button) {
            button.addEventListener("click", function () {
                state.mood = button.dataset.mood || "💬";
                $$(".mood-btn").forEach(function (btn) {
                    var active = btn === button;
                    btn.classList.toggle("on", active);
                    btn.setAttribute("aria-pressed", active ? "true" : "false");
                });
            });
        });
    }

    function insertEmoji(textarea, emoji) {
        var start = textarea.selectionStart;
        var end = textarea.selectionEnd;
        var value = textarea.value;
        textarea.value = value.slice(0, start) + emoji + value.slice(end);
        var pos = start + emoji.length;
        textarea.focus();
        textarea.setSelectionRange(pos, pos);
        updateCounter();
    }

    function bindEmojiPicker() {
        var toggle = $("#emojiToggle");
        var panel = $("#emojiPanel");
        var message = $("#message");
        if (!toggle || !panel || !message) return;

        function close() {
            panel.hidden = true;
            toggle.setAttribute("aria-expanded", "false");
        }

        toggle.addEventListener("click", function (event) {
            event.stopPropagation();
            panel.hidden = !panel.hidden;
            toggle.setAttribute("aria-expanded", panel.hidden ? "false" : "true");
        });

        $$("button", panel).forEach(function (button) {
            button.addEventListener("click", function () {
                insertEmoji(message, button.dataset.emoji || button.textContent);
                close();
            });
        });

        document.addEventListener("click", function (event) {
            if (!panel.hidden && !panel.contains(event.target) && event.target !== toggle && !toggle.contains(event.target)) {
                close();
            }
        });
    }

    async function manualRefresh() {
        var button = $("#refresh");
        button.classList.add("spin");
        await load();
        setTimeout(function () { button.classList.remove("spin"); }, 400);
    }

    function init() {
        var savedName = readLS("gb_name_v1", "");
        if (typeof savedName === "string" && savedName) {
            $("#name").value = savedName;
            $("#meAvatar").textContent = initial(savedName);
        }

        $("#name").addEventListener("input", function () {
            $("#meAvatar").textContent = initial(this.value);
        });

        // 留言输入框随内容自动增高（写留言区域自适应内容大小）
        function autoGrowMessage() {
            var ta = $("#message");
            if (!ta) return;
            ta.style.height = "auto";
            ta.style.height = Math.min(Math.max(ta.scrollHeight, 126), 420) + "px";
        }
        $("#message").addEventListener("input", function () { updateCounter(); autoGrowMessage(); });
        $("#message").addEventListener("keydown", function (event) {
            if ((event.ctrlKey || event.metaKey) && event.key === "Enter") {
                event.preventDefault();
                if ($("#sendBtn").disabled) return;
                if (typeof $("#composer").requestSubmit === "function") {
                    $("#composer").requestSubmit();
                } else {
                    submit(new Event("submit", { cancelable: true }));
                }
            }
        });

        $("#composer").addEventListener("submit", submit);
        $("#refresh").addEventListener("click", manualRefresh);
        $("#alertRetry").addEventListener("click", function () { load(); });
        $("#emptyAction").addEventListener("click", function () {
            if (this.dataset.action === "retry") {
                load();
                return;
            }
            $("#message").focus();
            $("#message").scrollIntoView({ behavior: "smooth", block: "center" });
        });

        bindMoods();
        bindEmojiPicker();
        bindDialog();
        updateCounter();
        autoGrowMessage();

        document.addEventListener("visibilitychange", function () {
            if (document.visibilityState === "visible" && Date.now() - lastLoad > 60000) {
                load();
            }
        });

        render();
        load();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
