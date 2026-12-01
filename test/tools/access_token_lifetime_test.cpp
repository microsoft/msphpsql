// Copyright (c) Microsoft Corporation. All rights reserved.
// Licensed under the MIT License.
#include <cassert>
#include <climits>
#include <cstdint>
#include <cstdlib>
#include <cstring>
#include <mutex>

using SQLHENV = void*;
struct ACCESSTOKEN { unsigned int dataSize; unsigned char data[1]; };
struct sqlsrv_conn {
    SQLHENV token_pool;
    ACCESSTOKEN* azure_ad_access_token;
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
    int env_a, env_b;
    auto open = [](SQLHENV env, bool connected) -> sqlsrv_conn {
        return {env, token_cache_get(env, "example", 7), connected, true};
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
    free_connection_handle(&reused);
    core_sqlsrv_cleanup_token_cache(&env_a);
    assert(erased == 1);
    free_connection_handle(&b);
    core_sqlsrv_cleanup_token_cache(&env_b);
    assert(erased == 2);

    a = open(&env_a, false);
    failed = open(&env_a, false);
    free_connection_handle(&a);
    assert(erased == 2);
    free_connection_handle(&failed);
    assert(erased == 3);

    auto unpooled = open(nullptr, true);
    unpooled.freed = false;
    free_connection_handle(&unpooled);
    assert(erased == 3);
    unpooled.freed = true;
    free_connection_handle(&unpooled);
    assert(erased == 4);
}
