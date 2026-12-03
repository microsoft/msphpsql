// Copyright (c) Microsoft Corporation. All rights reserved.
// Licensed under the MIT License.
#include <cassert>
#include <climits>
#include <cstdint>
#include <cstdlib>
#include <cstring>
#include <memory>
#include <mutex>
#include <string>
#include <unordered_map>
#include <vector>

using SQLHENV = void*;
#ifdef _MSC_VER
#pragma warning(push)
#pragma warning(disable:4200)
#endif
#include "token.inc"
#ifdef _MSC_VER
#pragma warning(pop)
#endif
struct sqlsrv_token_cache_entry;
struct sqlsrv_conn {
    SQLHENV token_pool;
    ACCESSTOKEN* azure_ad_access_token;
    sqlsrv_token_cache_entry* token_cache_entry;
    bool token_connected;
    bool freed;
    bool invalidate() { return freed; }
};

static int erased = 0;
static void core_sqlsrv_secure_zero(void* p, size_t n) { ++erased; memset(p, 0, n); }
#define SQL_SUCCEEDED(x) (x)
#define LOG(...) ((void)0)
#include "cache.inc"

int main()
{
    int env_a, env_b, env_c;
    auto open = [](SQLHENV env, bool connected, const std::string& token = "example") -> sqlsrv_conn {
        sqlsrv_conn conn = {env, nullptr, nullptr, connected, true};
        conn.azure_ad_access_token = token_cache_get(&conn, token.data(), token.size());
        assert(conn.azure_ad_access_token);
        return conn;
    };
    auto retire = [](SQLHENV env, int tokens) {
        int before = erased;
        core_sqlsrv_cleanup_token_cache(env);
        assert(erased == before + (TEST_WINDOWS_POOL_RETIREMENT ? tokens : 0));
    };
    auto a = open(&env_a, true);
    auto failed = open(&env_a, false);
    auto b = open(&env_b, true);
    assert(a.azure_ad_access_token == failed.azure_ad_access_token);
    assert(a.azure_ad_access_token != b.azure_ad_access_token);
    free_connection_handle(&a);
    free_connection_handle(&failed);
    assert(erased == 0);
    auto reused = open(&env_a, true);
    ACCESSTOKEN* retained = reused.azure_ad_access_token;
    free_connection_handle(&reused);
    retire(&env_a, 1);
#if !TEST_WINDOWS_POOL_RETIREMENT
    // A successful Unix environment free may leave both the pool and live handles intact.
    auto shared = open(&env_a, true);
    assert(shared.azure_ad_access_token == retained);
    retire(&env_a, 1);
    assert(memcmp(retained->data, "e\0x\0a\0m\0p\0l\0e\0", 14) == 0);
    auto other_module = open(&env_a, true);
    assert(shared.azure_ad_access_token == other_module.azure_ad_access_token);
    free_connection_handle(&shared);
    free_connection_handle(&other_module);
#else
    (void)retained;
#endif
    free_connection_handle(&b);
    retire(&env_b, 1);

    int before = erased;
    a = open(&env_a, false, "failed-only");
    failed = open(&env_a, false, "failed-only");
    free_connection_handle(&a);
    assert(erased == before);
    free_connection_handle(&failed);
    assert(erased == before + 1);

    before = erased;
    auto unpooled = open(nullptr, true);
    unpooled.freed = false;
    free_connection_handle(&unpooled);
    assert(erased == before);
    assert(unpooled.azure_ad_access_token);
    unpooled.freed = true;
    free_connection_handle(&unpooled);
    assert(erased == before + 1);

    before = erased;
    auto pinned = open(&env_b, false, "pinned");
    pinned.freed = false;
    free_connection_handle(&pinned);
    assert(erased == before);
    auto sharing_pinned = open(&env_b, false, "pinned");
    assert(pinned.azure_ad_access_token == sharing_pinned.azure_ad_access_token);
    free_connection_handle(&sharing_pinned);
    assert(erased == before);
    pinned.freed = true;
    free_connection_handle(&pinned);
    assert(erased == before + 1);

    const char high_bytes[] = {'x', static_cast<char>(0x80), '\0', static_cast<char>(0xff)};
    std::string binary_token(high_bytes, sizeof(high_bytes));
    a = open(&env_a, true, binary_token);
    failed = open(&env_a, false, binary_token);
    assert(a.azure_ad_access_token == failed.azure_ad_access_token);
    for (size_t i = 0; i < sizeof(high_bytes); ++i) {
        assert(static_cast<unsigned char>(a.azure_ad_access_token->data[2 * i]) ==
               static_cast<unsigned char>(high_bytes[i]));
        assert(a.azure_ad_access_token->data[2 * i + 1] == 0);
    }
    free_connection_handle(&a);
    free_connection_handle(&failed);
    retire(&env_a, TEST_WINDOWS_POOL_RETIREMENT ? 1 : 2);

    // Force a hash collision and verify exact-content matching and indexed removal.
    uint64_t hash = core_sqlsrv_hash_fnv1a_64("target", 6);
    auto collision = s_token_cache[&env_c].emplace(hash, sqlsrv_token_cache_entry{
        allocate_access_token("other!", 6), hash, 1, false});
    sqlsrv_conn colliding = {&env_c, collision->second.token, &collision->second, false, true};
    a = open(&env_c, false, "target");
    failed = open(&env_c, false, "target");
    assert(a.azure_ad_access_token != colliding.azure_ad_access_token);
    assert(a.azure_ad_access_token == failed.azure_ad_access_token);
    before = erased;
    free_connection_handle(&colliding);
    free_connection_handle(&a);
    assert(erased == before + 1);
    free_connection_handle(&failed);
    assert(erased == before + 2);

    // Keep references through repeated rehashes, then release in non-insertion order.
    std::vector<sqlsrv_conn> many;
    const size_t count = 12000;
    for (size_t i = 0; i < count; ++i) {
        many.push_back(open(&env_c, false, std::to_string(i)));
    }
    before = erased;
    for (size_t i = 0; i < count; ++i) {
        auto same = open(&env_c, false, std::to_string(i));
        assert(same.azure_ad_access_token == many[i].azure_ad_access_token);
        free_connection_handle(&same);
    }
    for (auto it = many.rbegin(); it != many.rend(); ++it) free_connection_handle(&*it);
    assert(erased == before + static_cast<int>(count));

    assert(!allocate_access_token("", static_cast<size_t>(UINT_MAX) / 2 + 1));
    assert(!allocate_access_token("", SIZE_MAX));

    // The test now simulates actual pool retirement, avoiding intentional process-lifetime leaks.
    for (auto& pool : s_token_cache) {
        for (auto& entry : pool.second) free_access_token(entry.second.token);
    }
    s_token_cache.clear();
}
