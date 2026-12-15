#include <cassert>
#include <cstdlib>
#include <vector>

#ifndef _Inout_
#define _Inout_
#endif
#ifndef _In_opt_
#define _In_opt_
#endif
#define SQL_SUCCEEDED(result) ((result) >= 0)
#define LOG(...) ((void)0)
using SQLRETURN = int;
const int SQL_RESET_PARAMS = 3;
namespace core {
    struct CoreException { int diagnostic = 50001; };
}

static SQLRETURN cancel_result;
static SQLRETURN reset_result;
static std::vector<int> calls;
struct sqlsrv_stmt;

struct test_params_container {
    bool data_pending = true;
    bool fail = true;
    bool send_next_packet(sqlsrv_stmt*)
    {
        if (fail) {
            throw core::CoreException();
        }
        return false;
    }
    void send_all_packets(sqlsrv_stmt* stmt) { send_next_packet(stmt); }
    void clean_up_param_data(bool)
    {
        calls.push_back(3);
        data_pending = false;
    }
};

struct sqlsrv_stmt {
    bool executed = true;
    bool past_next_result_end = false;
    test_params_container params_container;
    int handle() { return 1; }
    void free_param_data() { params_container.clean_up_param_data(false); }
};

static SQLRETURN SQLCancel(int)
{
    calls.push_back(1);
    return cancel_result;
}

static SQLRETURN SQLFreeStmt(int, int option)
{
    assert(option == SQL_RESET_PARAMS);
    calls.push_back(2);
    return reset_result;
}

#include "streaming_cleanup.inc"

using ss_sqlsrv_stmt = sqlsrv_stmt;
namespace ss {
    using SSException = core::CoreException;
}
static ss_sqlsrv_stmt* current_stmt;
static void close_active_stream(sqlsrv_stmt*) {}
#define PHP_FUNCTION(name) bool name()
#define LOG_FUNCTION(...) ((void)0)
#define PROCESS_PARAMS(stmt, ...) stmt = current_stmt
#define CHECK_SQL_ERROR_OR_WARNING(result, ...) if (!SQL_SUCCEEDED(result))
#define RETURN_TRUE return true
#define RETURN_FALSE return false
#define DIE(...) std::abort()
#include "streaming_cancel.inc"

int main()
{
    calls.clear();
    cancel_result = 0;
    reset_result = -1;
    sqlsrv_stmt cancelled;
    current_stmt = &cancelled;
    assert(!sqlsrv_cancel());
    assert(!cancelled.executed);
    assert(cancelled.params_container.data_pending);
    assert(calls == std::vector<int>({1, 2}));
    reset_result = 0;
    assert(sqlsrv_cancel());
    assert(!cancelled.params_container.data_pending);
    assert(calls == std::vector<int>({1, 2, 1, 2, 3}));

    for (bool automatic : {false, true}) {
        for (int cancel : {-1, 0, 1}) {
            for (int reset : {-1, 0}) {
                calls.clear();
                cancel_result = cancel;
                reset_result = reset;
                sqlsrv_stmt stmt;
                bool caught = false;
                try {
                    core_sqlsrv_send_stream_packet(&stmt, automatic);
                } catch (const core::CoreException& error) {
                    caught = true;
                    assert(error.diagnostic == 50001);
                }
                assert(caught);
                assert(!stmt.executed);
                assert(!stmt.params_container.data_pending);
                assert(calls == std::vector<int>({1, 2, 3}));
            }
        }
        calls.clear();
        sqlsrv_stmt complete;
        complete.params_container.fail = false;
        assert(!core_sqlsrv_send_stream_packet(&complete, automatic));
        assert(complete.executed);
        assert(calls == std::vector<int>({3}));
    }
}
