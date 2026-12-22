#ifndef PHP_PDO_SQLSRV_INT_H
#define PHP_PDO_SQLSRV_INT_H

//---------------------------------------------------------------------------------------------------------------------------------
// File: php_pdo_sqlsrv_int.h
//
// Contents: Internal declarations for the extension
//
// Microsoft Drivers 5.13 for PHP for SQL Server
// Copyright(c) Microsoft Corporation
// All rights reserved.
// MIT License
// Permission is hereby granted, free of charge, to any person obtaining a copy of this software and associated documentation files(the ""Software""), 
//  to deal in the Software without restriction, including without limitation the rights to use, copy, modify, merge, publish, distribute, sublicense, 
//  and / or sell copies of the Software, and to permit persons to whom the Software is furnished to do so, subject to the following conditions :
// The above copyright notice and this permission notice shall be included in all copies or substantial portions of the Software.
// THE SOFTWARE IS PROVIDED *AS IS*, WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, 
//  FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT.IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER 
//  LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS 
//  IN THE SOFTWARE.
//---------------------------------------------------------------------------------------------------------------------------------

#include "core_sqlsrv.h"
#include "version.h"

extern "C" {
  #include "pdo/php_pdo.h"
  #include "pdo/php_pdo_driver.h"
}

#include <vector>
#include <map>

//*********************************************************************************************************************************
// Global variables
//*********************************************************************************************************************************

// henv context for creating connections
extern sqlsrv_context* g_pdo_henv_cp;
extern sqlsrv_context* g_pdo_henv_ncp;

// used for getting the version information
extern HMODULE g_sqlsrv_hmodule;

// macros used to access the global variables.  Use these to make global variable access agnostic to threads
#ifdef ZTS
#define PDO_SQLSRV_G(v) TSRMG(pdo_sqlsrv_globals_id, zend_pdo_sqlsrv_globals *, v)
#else
#define PDO_SQLSRV_G(v) pdo_sqlsrv_globals.v
#endif

// INI settings and constants
// (these are defined as macros to allow concatenation as we do below)
#define INI_PDO_SQLSRV_CLIENT_BUFFER_MAX_SIZE "client_buffer_max_kb_size"
#define INI_PDO_SQLSRV_LOG   "log_severity"
#define INI_PDO_SQLSRV_MORE_ERRORS  "report_additional_errors"
#define INI_PREFIX           "pdo_sqlsrv."

#ifndef _WIN32
#define INI_PDO_SET_LOCALE_INFO                 "set_locale_info"
#endif

PHP_INI_BEGIN()
    STD_PHP_INI_ENTRY( INI_PREFIX INI_PDO_SQLSRV_LOG , "0", PHP_INI_ALL, OnUpdateLong, pdo_log_severity,
                         zend_pdo_sqlsrv_globals, pdo_sqlsrv_globals )
    STD_PHP_INI_ENTRY( INI_PREFIX INI_PDO_SQLSRV_CLIENT_BUFFER_MAX_SIZE , INI_BUFFERED_QUERY_LIMIT_DEFAULT, PHP_INI_ALL, OnUpdateLong,
                       client_buffer_max_size, zend_pdo_sqlsrv_globals, pdo_sqlsrv_globals )
    STD_PHP_INI_ENTRY(INI_PREFIX INI_PDO_SQLSRV_MORE_ERRORS, "1", PHP_INI_ALL, OnUpdateLong, report_additional_errors, zend_pdo_sqlsrv_globals, pdo_sqlsrv_globals)
#ifndef _WIN32
    STD_PHP_INI_ENTRY(INI_PREFIX INI_PDO_SET_LOCALE_INFO, "2", PHP_INI_ALL, OnUpdateLong, set_locale_info,
                        zend_pdo_sqlsrv_globals, pdo_sqlsrv_globals)
#endif
PHP_INI_END()


//*********************************************************************************************************************************
// Constants and Types
//*********************************************************************************************************************************

// sqlsrv driver specific PDO attributes
enum PDO_SQLSRV_ATTR {

    // The custom attributes for this driver:
    SQLSRV_ATTR_ENCODING = PDO_ATTR_DRIVER_SPECIFIC,
    SQLSRV_ATTR_QUERY_TIMEOUT,
    SQLSRV_ATTR_DIRECT_QUERY,
    SQLSRV_ATTR_CURSOR_SCROLL_TYPE,
    SQLSRV_ATTR_CLIENT_BUFFER_MAX_KB_SIZE,
    SQLSRV_ATTR_FETCHES_NUMERIC_TYPE,
    SQLSRV_ATTR_FETCHES_DATETIME_TYPE,
    SQLSRV_ATTR_FORMAT_DECIMALS,
    SQLSRV_ATTR_DECIMAL_PLACES,
    SQLSRV_ATTR_DATA_CLASSIFICATION,
    SQLSRV_ATTR_BATCH_ERROR_CONTINUE,
    SQLSRV_ATTR_PARAM_METADATA,
    SQLSRV_ATTR_DEFAULT_STR_LENGTH,
    SQLSRV_PARAM_DECLARED_STR_TYPE,
    SQLSRV_PARAM_DECLARED_STR_LENGTH
};

// valid set of values for TransactionIsolation connection option
namespace PDOTxnIsolationValues {
    
    const char READ_UNCOMMITTED[] = "READ_UNCOMMITTED";
    const char READ_COMMITTED[] = "READ_COMMITTED";
    const char REPEATABLE_READ[] = "REPEATABLE_READ";
    const char SERIALIZABLE[] = "SERIALIZABLE";
    const char SNAPSHOT[] = "SNAPSHOT";
}


//*********************************************************************************************************************************
// Initialization
//*********************************************************************************************************************************

// Basic string parser
class string_parser
{
    protected:
        const char* orig_str;
        sqlsrv_context* ctx;
        int len;
        int pos;
        unsigned int current_key;
        HashTable* element_ht;
        inline bool next(void);
        inline bool is_eos(void);
        inline bool is_white_space( _In_ char c );
        bool discard_white_spaces(void);
        void add_key_value_pair( _In_reads_(val_len) const char* value, _In_ int val_len );
};


//*********************************************************************************************************************************
// PDO DSN Parser
//*********************************************************************************************************************************

enum PDO_CONN_OPTIONS {
    PDO_CONN_OPTION_SERVER = SQLSRV_CONN_OPTION_DRIVER_SPECIFIC,
    PDO_CONN_OPTION_PASSWORD,
};

// The factory owns this buffer throughout parsing and connection establishment.
// Never retain password copies in Zend strings (including interned empty strings)
// or the ordinary options hash, whose destructor does not erase secret bytes.
class pdo_secure_password
{
    private:
        char* value;
        size_t length;

    public:
        pdo_secure_password() : value(NULL), length(0) {}
        pdo_secure_password(const pdo_secure_password&) = delete;
        pdo_secure_password& operator=(const pdo_secure_password&) = delete;

        ~pdo_secure_password()
        {
            reset();
        }

        void reset()
        {
            if (value != NULL) {
                core_sqlsrv_secure_zero(value, length + 1);
                sqlsrv_free(value);
                value = NULL;
                length = 0;
            }
        }

        // Input is a borrowed slice of the original DSN, never this buffer.
        void assign(_In_reads_bytes_(len) const char* input, _In_ size_t len)
        {
            reset(); // wipe superseded aliases before allocating their replacement
            value = static_cast<char*>(sqlsrv_malloc(len, sizeof(char), 1));
            length = len;
            if (len != 0) {
                memcpy(value, input, len);
            }
            value[len] = '\0';
        }

        const char* get() const { return value; }
        size_t size() const { return length; }
};

// Parser class used to parse DSN connection string.
class conn_string_parser : private string_parser
{
    enum States
    {
        FirstKeyValuePair,
        Key,
        Value,
        ValueContent1,
        ValueContent2,
        RCBEncountered,
        NextKeyValuePair,
    };

    private:
        const char* current_key_name;
        pdo_secure_password& password;
        void add_conn_option( _In_reads_(val_len) const char* value, _In_ int val_len );
        int discard_trailing_white_spaces( _In_reads_(buf_len) const char* str, _Inout_ int buf_len );
        void validate_key( _In_reads_(key_len) const char *key, _Inout_ int key_len);

    public:
        conn_string_parser( _In_ sqlsrv_context& ctx, _In_ const char* dsn, _In_ int len,
                            _In_ HashTable* conn_options_ht, _Inout_ pdo_secure_password& dsn_password );
        void parse_conn_string( void );
};


//*********************************************************************************************************************************
// PDO Query Parser
//*********************************************************************************************************************************

// Token types returned by the T-SQL lexer; the values match PDO's pdo_sql_parser.h.
enum pdo_sqlsrv_sql_token {
    PDO_SQLSRV_SQL_TOKEN_TEXT = 1,
    PDO_SQLSRV_SQL_TOKEN_BIND = 2,
    PDO_SQLSRV_SQL_TOKEN_BIND_POS = 3,
    PDO_SQLSRV_SQL_TOKEN_EOI = 6,
};

// Scans one token of [cur, end) using T-SQL lexical rules and sets *next to the end of the token.
// system_encoding is true when the query text is in the client code page (SQLSRV_ENCODING_SYSTEM).
int pdo_sqlsrv_lex_sql_token( _In_ const char* cur, _In_ const char* end, _In_ bool system_encoding, _Out_ const char** next );

// Whether the statement's query text is converted from the client code page.
bool pdo_sqlsrv_query_uses_system_encoding( _In_ sqlsrv_stmt* stmt );

// PDO scanner hook so that PDO core finds placeholders exactly where SQL Server would.
int pdo_sqlsrv_sql_scanner( _Inout_ pdo_scanner_t* s );

// Rewrites named markers to positional ones as pdo_parse_params does with pdo_sqlsrv_sql_scanner.
// names receives each named marker, with its colon, in query order; rewritten is set only if there are any.
// offsets receives the byte offset of every marker in query order. Returns false if named and positional markers are mixed.
bool pdo_sqlsrv_rewrite_named_markers( _In_ const zend_string* sql, _In_ bool system_encoding, _Inout_ std::string& rewritten,
                                       _Inout_ std::vector<std::string>& names, _Inout_ std::vector<size_t>& offsets );

struct pdo_sqlsrv_dbh;
struct pdo_sqlsrv_stmt;

// Locates a direct query's markers again if its query encoding has changed how they lex.
void pdo_sqlsrv_sync_direct_query( _Inout_ pdo_stmt_t* stmt );

// Applies a connection encoding change to its direct queries, or throws without changing any of them.
void pdo_sqlsrv_sync_connection_direct_queries( _Inout_ pdo_sqlsrv_dbh* dbh );

// Adds a direct query to, or removes it from, its connection's list.
void pdo_sqlsrv_track_direct_query( _Inout_ pdo_sqlsrv_stmt* driver_stmt );
void pdo_sqlsrv_untrack_direct_query( _Inout_ pdo_sqlsrv_stmt* driver_stmt );

// Identifies the statement for the scanner while the driver calls pdo_parse_params itself.
class pdo_sqlsrv_sql_scan_scope
{
    public:
        explicit pdo_sqlsrv_sql_scan_scope( _In_ sqlsrv_stmt* stmt );
        ~pdo_sqlsrv_sql_scan_scope();
        pdo_sqlsrv_sql_scan_scope( const pdo_sqlsrv_sql_scan_scope& ) = delete;
        pdo_sqlsrv_sql_scan_scope& operator=( const pdo_sqlsrv_sql_scan_scope& ) = delete;

    private:
        sqlsrv_stmt* previous;
};

// Clears any scope left behind when a request is aborted.
void pdo_sqlsrv_reset_sql_scan_scope( void );

// Parser class used to parse DSN named placeholders.
class sql_string_parser : private string_parser
{
    private:
        bool system_encoding;
    public:
        void add_key_int_value_pair( _In_ unsigned int value );
        sql_string_parser(_In_ sqlsrv_context& ctx, _In_ const char* sql_str, _In_ int len, _In_ HashTable* placeholder_ht,
                          _In_ bool system_encoding);
        void parse_sql_string(void);
};


//*********************************************************************************************************************************
// Connection
//*********************************************************************************************************************************

extern const connection_option PDO_CONN_OPTS[];

int pdo_sqlsrv_db_handle_factory( _Inout_ pdo_dbh_t *dbh, _In_opt_ zval *driver_options);

// a core layer pdo dbh object.  This object inherits and overrides the statement factory
struct pdo_sqlsrv_dbh : public sqlsrv_conn {

    zval* stmts;
    pdo_sqlsrv_stmt* direct_queries;    // direct queries with parameter markers, which follow encoding changes
    bool direct_query;
    long query_timeout;
    zend_long client_buffer_max_size;
    bool fetch_numeric;
    bool fetch_datetime;
    bool format_decimals;
    short decimal_places;
    short use_national_characters;
    bool emulate_prepare;
    zend_long default_str_length;

    pdo_sqlsrv_dbh( _In_ SQLHANDLE h, _In_ error_callback e, _In_ void* driver );
};


//*********************************************************************************************************************************
// Statement
//*********************************************************************************************************************************

struct stmt_option_encoding : public stmt_option_functor {
    virtual void operator()( _Inout_ sqlsrv_stmt* stmt, stmt_option const* /*opt*/, _In_ zval* value_z );
};

struct stmt_option_pdo_scrollable : public stmt_option_functor {
    virtual void operator()( _Inout_ sqlsrv_stmt* stmt, stmt_option const* /*opt*/, _In_ zval* value_z );
};

struct stmt_option_direct_query : public stmt_option_functor {
    virtual void operator()( _Inout_ sqlsrv_stmt* stmt, stmt_option const* /*opt*/, _In_ zval* value_z );
};

struct stmt_option_cursor_scroll_type : public stmt_option_functor {
    virtual void operator()( _Inout_ sqlsrv_stmt* stmt, stmt_option const* /*opt*/, _In_ zval* value_z );
};

struct stmt_option_emulate_prepares : public stmt_option_functor {
    virtual void operator()( _Inout_ sqlsrv_stmt* stmt, stmt_option const* /*opt*/, _In_ zval* value_z );
};

struct stmt_option_fetch_numeric : public stmt_option_functor {
    virtual void operator()( _Inout_ sqlsrv_stmt* stmt, stmt_option const* /*opt*/, _In_ zval* value_z );
};

struct stmt_option_fetch_datetime : public stmt_option_functor {
    virtual void operator()( _Inout_ sqlsrv_stmt* stmt, stmt_option const* /*opt*/, _In_ zval* value_z );
};

extern struct pdo_stmt_methods pdo_sqlsrv_stmt_methods;

struct pdo_sqlsrv_param_metadata
{
    sqlsrv_string_declaration declaration;
    SQLSRV_ENCODING encoding = SQLSRV_ENCODING_DEFAULT;
};

// a core layer pdo stmt object. This object inherits and overrides the callbacks necessary
struct pdo_sqlsrv_stmt : public sqlsrv_stmt {
    pdo_sqlsrv_stmt( _In_ sqlsrv_conn* c, _In_ SQLHANDLE handle, _In_ error_callback e, _In_ void* drv ) :
        sqlsrv_stmt( c, handle, e, drv ), 
        direct_query( false ),
        direct_query_subst_string( NULL ),
        direct_query_subst_string_len( 0 ),
        placeholders(NULL),
        placeholders_system_encoding( false ),
        direct_query_system_encoding( false ),
        prev_direct_query( NULL ),
        next_direct_query( NULL ),
        bound_column_param_types( NULL ),
        fetch_numeric( false ),
        fetch_datetime( false )
    {
        pdo_sqlsrv_dbh* db = static_cast<pdo_sqlsrv_dbh*>( c );
        direct_query = db->direct_query;
        fetch_numeric = db->fetch_numeric;
        fetch_datetime = db->fetch_datetime;
        format_decimals = db->format_decimals;
        decimal_places = db->decimal_places;
        query_timeout = db->query_timeout;
        default_str_length = db->default_str_length;
    }

    virtual ~pdo_sqlsrv_stmt( void );

    // driver specific conversion rules from a SQL Server/ODBC type to one of the SQLSRV_PHPTYPE_* constants
    // for PDO, everything is a string, so we return SQLSRV_PHPTYPE_STRING for all SQL types
    virtual sqlsrv_phptype sql_type_to_php_type( _In_ SQLINTEGER sql_type, _In_ SQLUINTEGER size, _In_ bool prefer_string_to_stream );

    bool direct_query;                        // flag set if the query should be executed directly or prepared
    const char* direct_query_subst_string;    // if the query is direct, hold the substitution string if using named parameters
    size_t direct_query_subst_string_len;        // length of query string used for direct queries
    HashTable* placeholders;                    // hashtable of named placeholders to keep track of params ordering in emulate prepare
    bool placeholders_system_encoding;          // query encoding the placeholders were located with
    bool direct_query_system_encoding;          // query encoding the direct query's named markers were located with
    pdo_sqlsrv_stmt* prev_direct_query;         // links in the connection's list of direct queries
    pdo_sqlsrv_stmt* next_direct_query;

    pdo_param_type* bound_column_param_types;
    bool fetch_numeric;
    bool fetch_datetime;
    zend_long default_str_length;
    std::map<SQLUSMALLINT, pdo_sqlsrv_param_metadata> parameter_metadata;
    std::map<SQLUSMALLINT, sqlsrv_string_declaration> parameter_sizes;
};


//*********************************************************************************************************************************
// Error Handling Functions
//*********************************************************************************************************************************

// represents the mapping between an error_code and the corresponding error message.
struct pdo_error {

    unsigned int error_code;
    sqlsrv_error_const sqlsrv_error;
};

// called when an error occurs in the core layer.  These routines are set as the error_callback in a
// context.  The context is passed to this function since it contains the function

bool pdo_sqlsrv_handle_env_error( _Inout_ sqlsrv_context& ctx, _In_opt_ unsigned int sqlsrv_error_code, _In_opt_ int warning, 
                                  _In_opt_ va_list* print_args );
bool pdo_sqlsrv_handle_dbh_error( _Inout_ sqlsrv_context& ctx, _In_opt_ unsigned int sqlsrv_error_code, _In_opt_ int warning, 
                                  _In_opt_ va_list* print_args );
bool pdo_sqlsrv_handle_stmt_error( _Inout_ sqlsrv_context& ctx, _In_opt_ unsigned int sqlsrv_error_code, _In_opt_ int warning, 
                                   _In_opt_ va_list* print_args );

// common routine to transfer a sqlsrv_context's error to a PDO zval
void pdo_sqlsrv_retrieve_context_error( _In_ sqlsrv_error const* last_error, _Out_ zval* pdo_zval );

// reset the errors from the last operation
inline void pdo_reset_dbh_error( _Inout_ pdo_dbh_t* dbh )
{
    strcpy_s( dbh->error_code, sizeof( dbh->error_code ), "00000" );    // 00000 means no error

    // release the last statement from the dbh so that error handling won't have a statement passed to it
    if( dbh->query_stmt ) {
        dbh->query_stmt = NULL;
        #if PHP_VERSION_ID < 80500
            zval_ptr_dtor( &dbh->query_stmt_zval );
        #else
            OBJ_RELEASE( dbh->query_stmt_obj );
            dbh->query_stmt_obj = NULL;
        #endif
    }

    // if the driver isn't valid, just return (PDO calls close sometimes more than once?)
    if( dbh->driver_data == NULL ) {
        return;
    }

    // reset the last error on the sqlsrv_context
    sqlsrv_context* ctx = static_cast<sqlsrv_conn*>( dbh->driver_data );
    
    if( ctx->last_error() ) {
        ctx->last_error().reset();
    }
}

#define PDO_LOG_NOTICE(message) \
   core_sqlsrv_register_severity_checker(pdo_severity_check); \
   LOG(SEV_NOTICE, message);

#define PDO_RESET_DBH_ERROR     pdo_reset_dbh_error( dbh );

inline void pdo_reset_stmt_error( _Inout_ pdo_stmt_t* stmt )
{
    strcpy_s( stmt->error_code, sizeof( stmt->error_code ), "00000" );    // 00000 means no error

    // if the driver isn't valid, just return (PDO calls close sometimes more than once?)
    if( stmt->driver_data == NULL ) {
        return;
    }

    // reset the last error on the sqlsrv_context
    sqlsrv_context* ctx = static_cast<sqlsrv_stmt*>( stmt->driver_data );
    
    if( ctx->last_error() ) {
        ctx->last_error().reset();
    }
}

#define PDO_RESET_STMT_ERROR    pdo_reset_stmt_error( stmt );

// validate the driver objects
#define PDO_VALIDATE_CONN  if( dbh->driver_data == NULL ) { DIE( "Invalid driver data in PDO object." ); }
#define PDO_VALIDATE_STMT  if( stmt->driver_data == NULL ) { DIE( "Invalid driver data in PDOStatement object." ); }


//*********************************************************************************************************************************
// Utility Functions
//*********************************************************************************************************************************

// List of PDO specific error messages.
enum PDO_ERROR_CODES {
  
    PDO_SQLSRV_ERROR_INVALID_DBH_ATTR = SQLSRV_ERROR_DRIVER_SPECIFIC,
    PDO_SQLSRV_ERROR_INVALID_STMT_ATTR,
    PDO_SQLSRV_ERROR_INVALID_ENCODING,
    PDO_SQLSRV_ERROR_INVALID_DRIVER_PARAM,
    PDO_SQLSRV_ERROR_PDO_STMT_UNSUPPORTED,
    PDO_SQLSRV_ERROR_UNSUPPORTED_DBH_ATTR,
    PDO_SQLSRV_ERROR_STMT_LEVEL_ATTR,
    PDO_SQLSRV_ERROR_READ_ONLY_DBH_ATTR,
    PDO_SQLSRV_ERROR_INVALID_STMT_OPTION,
    PDO_SQLSRV_ERROR_INVALID_CURSOR_TYPE,
    PDO_SQLSRV_ERROR_FUNCTION_NOT_IMPLEMENTED,
    PDO_SQLSRV_ERROR_PARAM_PARSE,
    PDO_SQLSRV_ERROR_LAST_INSERT_ID,
    PDO_SQLSRV_ERROR_INVALID_COLUMN_DRIVER_DATA,
    PDO_SQLSRV_ERROR_COLUMN_TYPE_DOES_NOT_SUPPORT_ENCODING,
    PDO_SQLSRV_ERROR_INVALID_DRIVER_COLUMN_ENCODING,
    PDO_SQLSRV_ERROR_INVALID_DRIVER_PARAM_TYPE,
    PDO_SQLSRV_ERROR_INVALID_DRIVER_PARAM_ENCODING,
    PDO_SQLSRV_ERROR_INVALID_PARAM_DIRECTION,
    PDO_SQLSRV_ERROR_INVALID_OUTPUT_STRING_SIZE,
    PDO_SQLSRV_ERROR_CURSOR_ATTR_AT_PREPARE_ONLY,
    PDO_SQLSRV_ERROR_INVALID_DSN_STRING,
    PDO_SQLSRV_ERROR_INVALID_DSN_KEY,
    PDO_SQLSRV_ERROR_INVALID_DSN_VALUE,
    PDO_SQLSRV_ERROR_SERVER_NOT_SPECIFIED,
    PDO_SQLSRV_ERROR_DSN_STRING_ENDED_UNEXPECTEDLY,
    PDO_SQLSRV_ERROR_EXTRA_SEMI_COLON_IN_DSN_STRING,
    SQLSRV_ERROR_UNESCAPED_RIGHT_BRACE_IN_DSN,
    PDO_SQLSRV_ERROR_RCB_MISSING_IN_DSN_VALUE,
    PDO_SQLSRV_ERROR_DQ_ATTR_AT_PREPARE_ONLY,
    PDO_SQLSRV_ERROR_INVALID_COLUMN_INDEX,
    PDO_SQLSRV_ERROR_INVALID_OUTPUT_PARAM_TYPE,
    PDO_SQLSRV_ERROR_INVALID_CURSOR_WITH_SCROLL_TYPE,
    PDO_SQLSRV_ERROR_EMULATE_INOUT_UNSUPPORTED,
    PDO_SQLSRV_ERROR_CE_DIRECT_QUERY_UNSUPPORTED,
    PDO_SQLSRV_ERROR_CE_EMULATE_PREPARE_UNSUPPORTED,
    PDO_SQLSRV_ERROR_EXTENDED_STRING_TYPE_INVALID,
    PDO_SQLSRV_ERROR_INVALID_PARAM_METADATA,
    PDO_SQLSRV_ERROR_PARAM_METADATA_UNSUPPORTED,
    PDO_SQLSRV_ERROR_INVALID_DEFAULT_STR_LENGTH
};

extern pdo_error PDO_ERRORS[];

#define THROW_PDO_ERROR( ctx, custom, ... ) \
    call_error_handler( ctx, custom, false, ## __VA_ARGS__ ); \
    throw pdo::PDOException();

namespace pdo {

    // an error which occurred in our PDO driver,  NOT an exception thrown by PDO
    struct PDOException : public core::CoreException {

        PDOException() : CoreException()
        {
        }
    };

} // namespace pdo

// check the global variable of pdo_sqlsrv severity whether the message qualifies to be logged with the LOG macro
bool pdo_severity_check(_In_ unsigned int severity);

#endif  /* PHP_PDO_SQLSRV_INT_H */
