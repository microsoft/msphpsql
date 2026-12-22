//----------------------------------------------------------------------------------------------------------------------------------
// Copyright (c) Microsoft Corporation. All rights reserved.
// Licensed under the MIT license. See LICENSE in the project root.
//----------------------------------------------------------------------------------------------------------------------------------

#ifndef SQLSRV_CORE_BINDINGS_H
#define SQLSRV_CORE_BINDINGS_H

#include <atomic>
#include <list>
#include <memory>
#include <vector>

// These objects must not contain Zend allocations or pointers into PHP objects.
struct sqlsrv_native_binding {
    SQLLEN indicator;
    std::vector<unsigned char> bytes;

    explicit sqlsrv_native_binding(SQLLEN length) : indicator(length) {}
};

struct sqlsrv_native_statement {
    SQLHANDLE handle;
    bool parameter_focus = false;
    std::vector<std::unique_ptr<sqlsrv_native_binding>> bindings;

    explicit sqlsrv_native_statement(SQLHANDLE value) : handle(value) {}
};

struct sqlsrv_native_connection {
    SQLHANDLE handle;
    SQLHANDLE environment;
    bool cleanup_failed = false;
    sqlsrv_native_connection* retained_next = nullptr;
    std::list<std::unique_ptr<sqlsrv_native_statement>> statements;

    sqlsrv_native_connection(SQLHANDLE connection, SQLHANDLE parent) : handle(connection), environment(parent) {}

    sqlsrv_native_statement* add_statement(SQLHANDLE handle_value)
    {
        std::unique_ptr<sqlsrv_native_statement> statement(new sqlsrv_native_statement(handle_value));
        statements.push_back(std::move(statement));
        return statements.back().get();
    }

    void remove_statement(sqlsrv_native_statement* statement)
    {
        for (auto it = statements.begin(); it != statements.end(); ++it) {
            if (it->get() == statement) {
                statements.erase(it);
                return;
            }
        }
    }
};

inline void sqlsrv_retain_native_connection(sqlsrv_native_connection* connection)
{
    // An unsuccessful native disconnect/release may outlive module shutdown.
    // The intrusive root requires no allocation on this failure path.
    static std::atomic<sqlsrv_native_connection*> retained(nullptr);
    sqlsrv_native_connection* head = retained.load(std::memory_order_relaxed);
    do {
        connection->retained_next = head;
    } while (!retained.compare_exchange_weak(head, connection,
        std::memory_order_release, std::memory_order_relaxed));
}

#endif
