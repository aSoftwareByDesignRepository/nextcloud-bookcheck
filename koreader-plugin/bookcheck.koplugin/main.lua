-- BookCheck sync for KOReader
-- Bundled with the BookCheck Nextcloud app (FM-13). The credential is created
-- in BookCheck settings and stored by KOReader like any sync password.
local WidgetContainer = require("ui/widget/container/widgetcontainer")
local Menu = require("ui/widget/menu")
local UIManager = require("ui/uimanager")
local InfoMessage = require("ui/widget/infomessage")
local MultiInputDialog = require("ui/widget/multiinputdialog")
local NetworkMgr = require("ui/network/manager")
local _ = require("gettext")

local BookCheck = WidgetContainer:extend{
    name = "bookcheck",
    is_doc_only = false,
}

local SETTINGS_KEY = "bookcheck_sync"
local API_ROOT = "/index.php/apps/bookcheck/koreader/sync"
local PLUGIN_VERSION = "1.0.0"

local function settings()
    return G_reader_settings:readSetting(SETTINGS_KEY) or {}
end

local function saveSettings(values)
    local current = settings()
    for key, value in pairs(values) do
        current[key] = value
    end
    G_reader_settings:saveSetting(SETTINGS_KEY, current)
end

local function trimBase(url)
    return (url or ""):gsub("/+$", "")
end

-- Minimal synchronous HTTP through LuaSocket, which KOReader ships.
local function http(method, url, body, headers)
    local http_client = require("socket.http")
    local ltn12 = require("ltn12")
    local https = require("ssl.https")
    local sink = {}
    local request_headers = headers or {}
    request_headers["Accept"] = "application/json"
    if body then
        request_headers["Content-Type"] = "application/json"
        request_headers["Content-Length"] = tostring(#body)
    end
    local client = http_client
    if url:match("^https://") then
        client = https
    end
    local ok, code = client.request{
        url = url,
        method = method or "GET",
        headers = request_headers,
        source = body and ltn12.source.string(body) or nil,
        sink = ltn12.sink.table(sink),
    }
    if not ok then
        return nil, tostring(code)
    end
    local text = table.concat(sink)
    local decoded = nil
    if text ~= "" then
        local ok_json, value = pcall(require("json").decode, text)
        if ok_json then
            decoded = value
        end
    end
    return tonumber(code), decoded
end

local B64 = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/"

local function base64(value)
    local out = {}
    local index = 1
    while index <= #value do
        local a, b, c = value:byte(index, index + 2)
        local n = (a or 0) * 65536 + (b or 0) * 256 + (c or 0)
        local c1 = math.floor(n / 262144) % 64
        local c2 = math.floor(n / 4096) % 64
        local c3 = math.floor(n / 64) % 64
        local c4 = n % 64
        out[#out + 1] = B64:sub(c1 + 1, c1 + 1) .. B64:sub(c2 + 1, c2 + 1)
            .. (b and B64:sub(c3 + 1, c3 + 1) or "=")
            .. (c and B64:sub(c4 + 1, c4 + 1) or "=")
        index = index + 3
    end
    return table.concat(out)
end

function BookCheck:authHeaders()
    local cfg = settings()
    if not cfg.server or not cfg.username or not cfg.credential then
        return nil
    end
    -- The device credential is not a Nextcloud password, and Nextcloud
    -- intercepts HTTP Basic before the app sees it. The BookCheck plugin
    -- therefore sends its own header pair; a Nextcloud app password can
    -- still be used with standard Basic auth.
    return {
        ["X-Auth-User"] = cfg.username,
        ["X-Auth-Token"] = cfg.credential,
    }
end

function BookCheck:request(method, path, body)
    local headers = self:authHeaders()
    if not headers then
        return nil, "not_configured"
    end
    local cfg = settings()
    local payload = nil
    if body ~= nil then
        payload = require("json").encode(body)
    end
    return http(method, trimBase(cfg.server) .. API_ROOT .. path, payload, headers)
end

function BookCheck:documentHash()
    local ok, hash = pcall(function()
        return self.ui.document:getDocumentHash()
    end)
    if ok and hash then
        return hash
    end
    return nil
end

function BookCheck:loginDialog()
    local cfg = settings()
    local dialog
    dialog = MultiInputDialog:new{
        title = _("BookCheck sync account"),
        fields = {
            { text = cfg.server or "https://", hint = "Server URL" },
            { text = cfg.username or "", hint = "Nextcloud user name" },
            { text = "", hint = "Sync password (shown once in BookCheck)" },
        },
        buttons = {
            {
                {
                    text = _("Cancel"),
                    callback = function() UIManager:close(dialog) end,
                },
                {
                    text = _("Save"),
                    is_enter_default = true,
                    callback = function()
                        local fields = dialog:getFields()
                        saveSettings{
                            server = trimBase(fields[1]),
                            username = fields[2],
                            credential = fields[3],
                        }
                        UIManager:close(dialog)
                        self:checkAuth()
                    end,
                },
            },
        },
    }
    UIManager:show(dialog)
    dialog:onShowKeyboard()
end

function BookCheck:checkAuth()
    local code, body = self:request("GET", "/users/auth")
    if code == 200 then
        UIManager:show(InfoMessage:new{ text = _("BookCheck sync is connected.") })
    else
        UIManager:show(InfoMessage:new{ text = _("BookCheck sync failed. Check the server URL and sync password.") })
    end
    return code, body
end

function BookCheck:pullProgress(silent)
    local document = self:documentHash()
    if not document then
        UIManager:show(InfoMessage:new{ text = _("This document has no content hash.") })
        return
    end
    local code, body = self:request("GET", "/syncs/progress/" .. document)
    if code == 200 and body then
        self.ui.doc_settings:saveSetting("last_xpointer", body.progress)
        self.ui.doc_settings:saveSetting("percent_finished", tonumber(body.percentage) or 0)
        if not silent then
            UIManager:show(InfoMessage:new{ text = _("Progress saved from BookCheck. Reopen the book to apply it.") })
        end
    elseif not silent then
        UIManager:show(InfoMessage:new{ text = _("No synced progress for this book yet.") })
    end
    return code, body
end

function BookCheck:pushProgress(silent)
    local document = self:documentHash()
    if not document then
        return
    end
    local percentage = tonumber(self.ui.doc_settings:readSetting("percent_finished")) or 0
    local progress = self.ui.doc_settings:readSetting("last_xpointer") or ""
    local payload = {
        document = document,
        progress = progress,
        percentage = percentage,
        device = "KOReader",
        device_id = settings().username or "koreader",
        timestamp = os.time(),
        plugin_version = PLUGIN_VERSION,
    }
    local code = self:request("PUT", "/syncs/progress", payload)
    if code == 200 and not silent then
        UIManager:show(InfoMessage:new{ text = _("Progress sent to BookCheck.") })
    end
    return code
end

function BookCheck:postPageEvent()
    local document = self:documentHash()
    if not document then
        return
    end
    self:request("POST", "/syncs/events", {
        document = document,
        events = {{ timestamp = os.time() }},
    })
end

function BookCheck:syncStatus()
    local document = self:documentHash()
    if not document then
        return
    end
    local status = self.ui.doc_settings:readSetting("summary", {}).status or nil
    local rating = self.ui.doc_settings:readSetting("rating")
    self:request("POST", "/syncs/state", {
        document = document,
        status = status,
        rating = rating,
        timestamp = os.time(),
    })
end

function BookCheck:pullPending()
    local document = self:documentHash()
    if not document then
        return
    end
    local code, body = self:request("GET", "/syncs/pending/" .. document)
    if code == 200 and body and body.pending and #body.pending > 0 then
        local uuids = {}
        for _, entry in ipairs(body.pending) do
            uuids[#uuids + 1] = entry.uuid
        end
        self:request("POST", "/syncs/pending/ack", { uuids = uuids })
        UIManager:show(InfoMessage:new{ text = _("Deleted highlights were acknowledged.") })
    end
end

function BookCheck:fullSync()
    if not NetworkMgr:isOnline() then
        NetworkMgr:promptWifiOn()
        return
    end
    self:pullProgress(true)
    self:pushProgress(true)
    self:syncStatus()
    self:pullPending()
    UIManager:show(InfoMessage:new{ text = _("BookCheck sync finished.") })
end

function BookCheck:addToMainMenu(menu_items)
    menu_items.bookcheck = {
        text = _("BookCheck sync"),
        sorting_hint = "tools",
        sub_item_table = {
            {
                text = _("Set up sync account"),
                callback = function() self:loginDialog() end,
            },
            {
                text = _("Check connection"),
                callback = function() self:checkAuth() end,
            },
            {
                text = _("Full sync for this book"),
                callback = function() self:fullSync() end,
            },
            {
                text = _("Pull progress from BookCheck"),
                callback = function() self:pullProgress(false) end,
            },
            {
                text = _("Push progress to BookCheck"),
                callback = function() self:pushProgress(false) end,
            },
        },
    }
end

function BookCheck:init()
    self.ui.menu:registerToMainMenu(self)
end

return BookCheck
