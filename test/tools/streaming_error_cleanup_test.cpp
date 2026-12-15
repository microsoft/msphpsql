#include <algorithm>
#include <cassert>
#include <cstdlib>
#include <cstring>
#include <map>
#include <memory>
#include <mutex>
#include <vector>

#ifndef _Inout_
#define _Inout_
#endif
#ifndef _In_opt_
#define _In_opt_
#endif
#define SQL_SUCCEEDED(result) ((result) >= 0)
#define LOG(...) ((void)0)
#define CHECK_CUSTOM_ERROR(condition, ...) if (condition)
#define CHECK_SQL_ERROR_OR_WARNING(result, ...) if (!SQL_SUCCEEDED(result))
using SQLRETURN = int;
using SQLHANDLE = int;
using SQLLEN = long long;
using SQLPOINTER = void*;
using SQLWCHAR = unsigned short;
const int SQL_RESET_PARAMS = 3;
const int SQL_SUCCESS = 0;
const int SQL_SOPT_SS_PARAM_FOCUS = 1236;
const int SQL_IS_INTEGER = -6;
const int SQL_HANDLE_DBC = 2;
const int SQL_ROLLBACK = 1;
const int SQL_HANDLE_STMT = 3;
const int SQL_NULL_HANDLE = 0;
const int SQL_NULL_DATA = -1;
const int SQL_DATA_AT_EXEC = -2;
const int SQL_NTS = -3;
const int SQL_PARAM_INPUT = 1;
const int SQL_SS_TABLE = -153;
namespace core {
    struct CoreException { int diagnostic = 50001; };
}

static SQLRETURN cancel_result;
static SQLRETURN reset_result;
static SQLRETURN free_result;
static SQLRETURN disconnect_result;
static std::vector<int> calls;
struct sqlsrv_stmt;
struct sqlsrv_param;
#include "streaming_binding_type.inc"

struct sqlsrv_param {
    bool was_null = false;
    SQLLEN strlen_or_indptr = 0;
    SQLPOINTER buffer = nullptr;
    SQLLEN buffer_length = 0;
    int direction = SQL_PARAM_INPUT;
    int sql_data_type = 0;
    int param_pos = 0;
    int c_data_type = 0;
    int column_size = 0;
    int decimal_digits = 0;
    sqlsrv_param_binding* binding = nullptr;
#include "streaming_binding_detach.inc"
    void update_binding();
    void bind_param(sqlsrv_stmt*);
};

struct test_params_container {
    bool data_pending = true;
    bool fail = true;
    std::map<int, sqlsrv_param*> input_params;
    std::map<int, sqlsrv_param*> output_params;
    bool send_next_packet(sqlsrv_stmt*)
    {
        if (fail) {
            throw core::CoreException();
        }
        return false;
    }
    void send_all_packets(sqlsrv_stmt* stmt) { send_next_packet(stmt); }
    void clean_up_param_data(bool = false)
    {
        calls.push_back(3);
        data_pending = false;
        for (auto& parameter : input_params) {
            parameter.second->detach_binding();
        }
        for (auto& parameter : output_params) {
            parameter.second->detach_binding();
        }
        input_params.clear();
        output_params.clear();
    }
};

struct sqlsrv_stmt {
    bool executed = true;
    bool retired = false;
    bool reset_bindings_before_execute = false;
    bool tvp_parameter_focus = false;
    bool past_next_result_end = false;
    SQLHANDLE retired_handle = SQL_NULL_HANDLE;
    SQLHANDLE binding_connection = 42;
    SQLHANDLE active_handle = 1;
    std::vector<std::unique_ptr<sqlsrv_param_binding>> bound_parameters;
    test_params_container params_container;
    SQLHANDLE handle() { return active_handle; }
    SQLHANDLE detach_handle()
    {
        SQLHANDLE handle = active_handle;
        active_handle = SQL_NULL_HANDLE;
        return handle;
    }
    void check_not_retired();
    void reset_bindings();
    void clear_bindings();
    void retire();
    void release_bound_handle();
    void free_param_data() { params_container.clean_up_param_data(); }
};

static SQLRETURN SQLCancel(SQLHANDLE)
{
    calls.push_back(1);
    return cancel_result;
}

static SQLRETURN SQLFreeStmt(SQLHANDLE, int option)
{
    assert(option == SQL_RESET_PARAMS);
    calls.push_back(2);
    return reset_result;
}

static SQLRETURN SQLFreeHandle(int type, SQLHANDLE handle)
{
    assert(type == SQL_HANDLE_STMT && handle != SQL_NULL_HANDLE);
    calls.push_back(4);
    return free_result;
}

static SQLRETURN SQLSetStmtAttr(SQLHANDLE, int attribute, SQLPOINTER value, int)
{
    assert(attribute == SQL_SOPT_SS_PARAM_FOCUS && value == nullptr);
    calls.push_back(5);
    return 0;
}

static SQLPOINTER odbc_buffer;
static SQLLEN* odbc_indicator;
namespace core {
    static void SQLBindParameter(sqlsrv_stmt*, int, int, int, int, int, int,
        SQLPOINTER value, SQLLEN, SQLLEN* indicator)
    {
        odbc_buffer = value;
        odbc_indicator = indicator;
    }
}

#include "streaming_lifecycle.inc"
#include "streaming_binding.inc"
#include "streaming_cleanup.inc"

struct sqlsrv_conn {
    SQLHANDLE handle() { return 42; }
};
namespace core {
    static void SQLEndTran(int, sqlsrv_conn*, int) {}
}
static SQLRETURN SQLDisconnect(SQLHANDLE) { return disconnect_result; }
static void free_connection_handle(sqlsrv_conn*) {}
static void sqlsrv_free(sqlsrv_conn* conn) { delete conn; }
#include "streaming_connection_close.inc"

using ss_sqlsrv_stmt = sqlsrv_stmt;
namespace ss {
    using SSException = core::CoreException;
}
static ss_sqlsrv_stmt* current_stmt;
static void close_active_stream(sqlsrv_stmt*) {}
#define PHP_FUNCTION(name) bool name()
#define LOG_FUNCTION(...) ((void)0)
#define PROCESS_PARAMS(stmt, ...) stmt = current_stmt
#define RETURN_TRUE return true
#define RETURN_FALSE return false
#define DIE(...) std::abort()
#include "streaming_cancel.inc"

static void automatic_execute(sqlsrv_stmt* stmt)
{
    try {
        core_sqlsrv_send_stream_packet(stmt, true);
    } catch (core::CoreException& e) {
#include "streaming_execute_error.inc"
    }
}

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
                for (int release : {-1, 0}) {
                    calls.clear();
                    cancel_result = cancel;
                    reset_result = reset;
                    free_result = release;
                    sqlsrv_stmt stmt;
                    sqlsrv_param param;
                    stmt.params_container.input_params[0] = &param;
                    {
                        char input[] = "original";
                        param.buffer = input;
                        param.buffer_length = sizeof(input);
                        param.strlen_or_indptr = sizeof(input) - 1;
                        param.bind_param(&stmt);
                    }
                    bool caught = false;
                    try {
                        if (automatic) {
                            automatic_execute(&stmt);
                        } else {
                            core_sqlsrv_send_stream_packet(&stmt, false);
                        }
                    } catch (const core::CoreException& error) {
                        caught = true;
                        assert(error.diagnostic == 50001);
                    }
                    assert(caught && !stmt.executed && !stmt.params_container.data_pending);
                    assert(param.binding == nullptr);
                    std::vector<int> expected{1, 2};
                    if (reset < 0) {
                        expected.push_back(4);
                        assert(stmt.retired && stmt.handle() == SQL_NULL_HANDLE);
                        bool rejected = false;
                        try {
                            stmt.check_not_retired();
                        } catch (const core::CoreException&) {
                            rejected = true;
                        }
                        assert(rejected);
                    }
                    expected.push_back(3);
                    if (automatic) {
                        expected.push_back(3);
                    }
                    assert(calls == expected);
                    if (reset >= 0 || release < 0) {
                        assert(std::strcmp(static_cast<const char*>(odbc_buffer), "original") == 0);
                        assert(*odbc_indicator == 8);
                    }
                    if (release < 0) {
                        stmt.release_bound_handle();
                        assert(stmt.bound_parameters.empty());
                        assert(retired_bindings().at(42).size() == 1);
                        auto& retained = retired_bindings().at(42).front().front();
                        assert(std::strcmp(reinterpret_cast<const char*>(retained->bytes.data()), "original") == 0);
                        assert(retained->indicator == 8);
                        assert(retained->parameter == nullptr);
                        disconnect_result = -1;
                        core_sqlsrv_close(new sqlsrv_conn);
                        assert(retired_bindings().at(42).size() == 1);
                        assert(retained->indicator == 8);
                        disconnect_result = 0;
                        core_sqlsrv_close(new sqlsrv_conn);
                        assert(retired_bindings().empty());
                    } else {
                        stmt.release_bound_handle();
                        assert(stmt.bound_parameters.empty());
                    }
                }
            }
        }
        calls.clear();
        sqlsrv_stmt complete;
        complete.params_container.fail = false;
        assert(!core_sqlsrv_send_stream_packet(&complete, automatic));
        assert(complete.executed && !complete.retired);
        assert(calls == std::vector<int>({3}));
    }

    sqlsrv_stmt reusable;
    sqlsrv_param cell;
    long long value = 7;
    cell.buffer = &value;
    cell.buffer_length = sizeof(value);
    cell.strlen_or_indptr = sizeof(value);
    cell.bind_param(&reusable);
    reusable.params_container.input_params[0] = &cell;
    value = 9;
    cell.update_binding();
    long long copied;
    std::memcpy(&copied, odbc_buffer, sizeof(copied));
    assert(copied == 9);
    reset_result = 0;
    reusable.tvp_parameter_focus = true;
    calls.clear();
    reusable.reset_bindings();
    assert(calls == std::vector<int>({5, 2}));
    assert(reusable.bound_parameters.empty() && cell.binding == nullptr);
    assert(!reusable.retired);
}
