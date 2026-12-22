//---------------------------------------------------------------------------------------------------------------------------------
// File: pdo_parser.cpp
//
// Contents: Implements a parser to parse the PDO DSN.
//
// Copyright Microsoft Corporation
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

extern "C" {
  #include "php_pdo_sqlsrv.h"
}

#include "php_pdo_sqlsrv_int.h"

// Constructor
conn_string_parser:: conn_string_parser( _In_ sqlsrv_context& ctx, _In_ const char* dsn, _In_ int len,
                                        _In_ HashTable* conn_options_ht, _Inout_ pdo_secure_password& dsn_password ) :
    password(dsn_password)
{
    this->orig_str = dsn;
    this->len = len;
    this->element_ht = conn_options_ht;
    this->pos = -1;
    this->ctx = &ctx;
    this->current_key = 0;
    this->current_key_name = NULL;
}

sql_string_parser:: sql_string_parser( _In_ sqlsrv_context& ctx, _In_ const char* sql_str, _In_ int len, _In_ HashTable* placeholders_ht,
                                      _In_ bool system_encoding ) :
    system_encoding( system_encoding )
{
    this->orig_str = sql_str;
    this->len = len;
    this->element_ht = placeholders_ht;
    this->pos = -1;
    this->ctx = &ctx;
    this->current_key = 0;
}

// Move to the next character
inline bool string_parser::next( void )
{
    // if already at the end then return false
    if( this->is_eos() ) {

        return false;
    }

    SQLSRV_ASSERT( this->pos < len, "Unexpected cursor position in conn_string_parser::next" );

    this->pos++;

    if ( this->is_eos() ) {

        return false;
    }

    return true;
}

// Check for end of string.
inline bool string_parser::is_eos( void )
{
    if( this->pos == len )
    {
        return true; // EOS
    }

    SQLSRV_ASSERT(this->pos < len, "Unexpected cursor position in conn_string_parser::is_eos" );

    return false;
}

// Check for white space.
inline bool string_parser::is_white_space( _In_ char c )
{
    if( c == ' ' || c == '\r' || c == '\n' || c == '\t' ) {
        return true;
    }
    return false;
}

// Discard any trailing white spaces.
int conn_string_parser::discard_trailing_white_spaces( _In_reads_(buf_len) const char* str, _Inout_ int buf_len )
{
    const char* end = str + ( buf_len - 1 );

    while(( this->is_white_space( *end ) ) && (buf_len > 0) ) {

        buf_len--;
        end--;
    }

    return buf_len;
}

// Discard white spaces.
bool string_parser::discard_white_spaces()
{
    if( this->is_eos() ) {

        return false;
    }

    while( this->is_white_space( this->orig_str[pos] )) {

        if( !next() )
            return false;
    }

    return true;
}

// Add a key-value pair to the hashtable
void string_parser::add_key_value_pair( _In_reads_(val_len) const char* value, _In_ int val_len )
{
    zval value_z;
    ZVAL_UNDEF( &value_z );

    if( val_len == 0 ) {

        ZVAL_STRINGL( &value_z, "", 0);
    }
    else {

        ZVAL_STRINGL( &value_z, const_cast<char*>( value ), val_len );
    }

    core::sqlsrv_zend_hash_index_update( *ctx, this->element_ht, this->current_key, &value_z );
}

// Intercept password values before the ordinary helper makes a Zend string copy.
// The factory's secure owner also covers parser failures and overwritten aliases.
void conn_string_parser::add_conn_option( _In_reads_(val_len) const char* value, _In_ int val_len )
{
    if (this->current_key == PDO_CONN_OPTION_PASSWORD) {
        this->password.assign(value, static_cast<size_t>(val_len));
    }
    else {
        add_key_value_pair(value, val_len);
    }
}

// Add a key-value pair to the hashtable with int value
void sql_string_parser::add_key_int_value_pair( _In_ unsigned int value ) {
    zval value_z;
    ZVAL_LONG( &value_z, value );

    core::sqlsrv_zend_hash_index_update( *ctx, this->element_ht, this->current_key, &value_z );
}

// Validate a given DSN keyword.
void conn_string_parser::validate_key( _In_reads_(key_len) const char *key, _Inout_ int key_len )
{
    int new_len = discard_trailing_white_spaces( key, key_len );

    for( int i=0; PDO_CONN_OPTS[i].conn_option_key != SQLSRV_CONN_OPTION_INVALID; ++i )
    {
        // discard the null terminator.
        if( static_cast<size_t>(new_len) == ( PDO_CONN_OPTS[i].sqlsrv_len - 1 ) && !strncasecmp( key, PDO_CONN_OPTS[i].sqlsrv_name, new_len )) {

            this->current_key = PDO_CONN_OPTS[i].conn_option_key;
            this->current_key_name = PDO_CONN_OPTS[i].sqlsrv_name;
            return;
        }
    }

    // encountered an invalid key, throw error.
    sqlsrv_malloc_auto_ptr<char> key_name;
    key_name = static_cast<char*>( sqlsrv_malloc( new_len + 1 ));
    memcpy_s( key_name, new_len + 1 ,key, new_len );

    key_name[new_len] = '\0';

    THROW_PDO_ERROR( this->ctx, PDO_SQLSRV_ERROR_INVALID_DSN_KEY, static_cast<char*>( key_name ), NULL );
}

namespace {

// Statement whose query text the driver is passing to pdo_parse_params itself.
thread_local sqlsrv_stmt* driver_scan_stmt = NULL;

// placeholder only accepts numbers, upper and lower case alphabets and underscore
inline bool is_placeholder_char( _In_ char c )
{
    return ( c >= '0' && c <= '9' ) || ( c >= 'A' && c <= 'Z' ) || ( c >= 'a' && c <= 'z' ) || c == '_';
}

// Whether c starts a double-byte character in the client code page used for SQLSRV_ENCODING_SYSTEM,
// whose trailing byte may then equal an ASCII delimiter such as '[' or ']'.
inline bool is_system_lead_byte( _In_ char c )
{
#ifdef _WIN32
    return IsDBCSLeadByte( static_cast<BYTE>( c )) != FALSE;
#else
    unsigned char b = static_cast<unsigned char>( c );
    UINT code_page = SystemLocale::Singleton().AnsiCP();
    // GB18030 four-byte sequences step as two lead/trail pairs, neither containing a delimiter
    bool other_dbcs = code_page == 936 || code_page == 949 || code_page == 950 || code_page == 54936;
    return code_page == 932 ? (( b >= 0x81 && b <= 0x9F ) || ( b >= 0xE0 && b <= 0xFC )) : ( other_dbcs && b >= 0x81 && b <= 0xFE );
#endif
}

inline const char* next_char( _In_ const char* p, _In_ const char* end, _In_ bool system_encoding )
{
    return ( system_encoding && p + 1 < end && is_system_lead_byte( *p )) ? p + 2 : p + 1;
}

// Skip a quoted string or delimited identifier, where a doubled closing delimiter is an escape.
// An unterminated one runs to the end, as SQL Server would treat it.
const char* skip_delimited( _In_ const char* cur, _In_ const char* end, _In_ char close, _In_ bool system_encoding )
{
    while ( cur < end ) {
        if ( *cur == close ) {
            ++cur;
            if ( cur < end && *cur == close ) {
                ++cur;
            }
            else {
                return cur;
            }
        }
        else {
            cur = next_char( cur, end, system_encoding );
        }
    }
    return end;
}

// The statement whose query PDO is scanning: the driver's own scan during prepare, otherwise the
// PDOStatement whose emulated prepare PDO is expanding (PDO calls the scanner from its execute method).
sqlsrv_stmt* scanning_stmt( _In_ const char* cur )
{
    if ( driver_scan_stmt != NULL ) {
        return driver_scan_stmt;
    }

    zend_execute_data* execute_data = EG( current_execute_data );
    zend_class_entry* ce = ( execute_data != NULL && Z_TYPE( execute_data->This ) == IS_OBJECT ) ? Z_OBJCE( execute_data->This ) : NULL;
    while ( ce != NULL && strcmp( ZSTR_VAL( ce->name ), "PDOStatement" ) != 0 ) {
        ce = ce->parent;
    }

    pdo_stmt_t* stmt = ( ce != NULL ) ? Z_PDO_STMT_P( &execute_data->This ) : NULL;
    bool owns_query = stmt != NULL && stmt->methods == &pdo_sqlsrv_stmt_methods && stmt->driver_data != NULL &&
                      stmt->query_string != NULL && cur >= ZSTR_VAL( stmt->query_string ) &&
                      cur <= ZSTR_VAL( stmt->query_string ) + ZSTR_LEN( stmt->query_string );
    return owns_query ? static_cast<sqlsrv_stmt*>( stmt->driver_data ) : NULL;
}

}

pdo_sqlsrv_sql_scan_scope::pdo_sqlsrv_sql_scan_scope( _In_ sqlsrv_stmt* stmt ) :
    previous( driver_scan_stmt )
{
    driver_scan_stmt = stmt;
}

pdo_sqlsrv_sql_scan_scope::~pdo_sqlsrv_sql_scan_scope()
{
    driver_scan_stmt = previous;
}

void pdo_sqlsrv_reset_sql_scan_scope( void )
{
    driver_scan_stmt = NULL;
}

// The query text is converted to UTF-16 with the same encoding in core_sqlsrv_prepare and core_sqlsrv_execute.
bool pdo_sqlsrv_query_uses_system_encoding( _In_ sqlsrv_stmt* stmt )
{
    SQLSRV_ENCODING encoding = stmt->encoding() == SQLSRV_ENCODING_DEFAULT ? stmt->conn->encoding() : stmt->encoding();
    return encoding == SQLSRV_ENCODING_SYSTEM;
}

// T-SQL lexer shared by PDO's parameter substitution and the driver's placeholder bookkeeping.
// Unlike PDO's default scanner, it nests block comments and recognizes [bracketed] identifiers,
// so markers that SQL Server treats as comment or identifier text are never bound.
// system_encoding steps over double-byte characters of the client code page.
int pdo_sqlsrv_lex_sql_token( _In_ const char* cur, _In_ const char* end, _In_ bool system_encoding, _Out_ const char** next )
{
    if ( cur >= end ) {
        *next = end;
        return PDO_SQLSRV_SQL_TOKEN_EOI;
    }

    const char* p = cur;
    int token = PDO_SQLSRV_SQL_TOKEN_TEXT;

    switch ( *p ) {
        case '\'':
        case '"':
            p = skip_delimited( p + 1, end, *p, system_encoding );
            break;
        case '[':
            p = skip_delimited( p + 1, end, ']', system_encoding );
            break;
        case '/':
            if ( p + 1 < end && p[1] == '*' ) {
                int depth = 1;
                p += 2;
                while ( p < end && depth > 0 ) {
                    if ( p + 1 < end && p[0] == '/' && p[1] == '*' ) {
                        ++depth;
                        p += 2;
                    }
                    else if ( p + 1 < end && p[0] == '*' && p[1] == '/' ) {
                        --depth;
                        p += 2;
                    }
                    else {
                        p = next_char( p, end, system_encoding );
                    }
                }
            }
            else {
                ++p;
            }
            break;
        case '-':
            // a line comment ends at a carriage return or a line feed
            if ( p + 1 < end && p[1] == '-' ) {
                while ( p < end && *p != '\n' && *p != '\r' ) {
                    p = next_char( p, end, system_encoding );
                }
            }
            else {
                ++p;
            }
            break;
        case ':':
            if ( p + 1 < end && p[1] == ':' ) {
                while ( p < end && *p == ':' ) {
                    ++p;
                }
            }
            else if ( p + 1 < end && is_placeholder_char( p[1] )) {
                ++p;
                while ( p < end && is_placeholder_char( *p )) {
                    ++p;
                }
                token = PDO_SQLSRV_SQL_TOKEN_BIND;
            }
            else {
                ++p;
            }
            break;
        case '?':
            if ( p + 1 < end && p[1] == '?' ) {
                while ( p < end && *p == '?' ) {
                    ++p;
                }
            }
            else {
                ++p;
                token = PDO_SQLSRV_SQL_TOKEN_BIND_POS;
            }
            break;
        default:
            do {
                p = next_char( p, end, system_encoding );
            } while ( p < end && *p != ':' && *p != '?' && *p != '"' && *p != '\'' && *p != '/' && *p != '-' && *p != '[' );
            break;
    }

    *next = p;
    return token;
}

int pdo_sqlsrv_sql_scanner( _Inout_ pdo_scanner_t* s )
{
    // PDO sets end one past the query's terminating NUL
    s->tok = s->cur;
    sqlsrv_stmt* stmt = scanning_stmt( s->cur );
    bool system_encoding = stmt != NULL && pdo_sqlsrv_query_uses_system_encoding( stmt );
    return pdo_sqlsrv_lex_sql_token( s->cur, s->end - 1, system_encoding, &s->cur );
}

bool pdo_sqlsrv_rewrite_named_markers( _In_ const zend_string* sql, _In_ bool system_encoding, _Inout_ std::string& rewritten,
                                       _Inout_ std::vector<std::string>& names, _Inout_ std::vector<size_t>& offsets )
{
    const char* begin = ZSTR_VAL( sql );
    const char* end = begin + ZSTR_LEN( sql );
    const char* cur = begin;
    const char* next = NULL;
    bool positional = false;
    std::string text;
    int token;

    rewritten.clear();
    names.clear();
    offsets.clear();
    while (( token = pdo_sqlsrv_lex_sql_token( cur, end, system_encoding, &next )) != PDO_SQLSRV_SQL_TOKEN_EOI ) {
        // like PDO, a marker directly after an alphanumeric byte is text
        if ( token == PDO_SQLSRV_SQL_TOKEN_BIND && !( cur > begin && isalnum( static_cast<unsigned char>( cur[-1] )))) {
            names.emplace_back( cur, static_cast<size_t>( next - cur ));
            offsets.push_back( static_cast<size_t>( cur - begin ));
            text += '?';
        }
        else {
            if ( token == PDO_SQLSRV_SQL_TOKEN_BIND_POS ) {
                positional = true;
                offsets.push_back( static_cast<size_t>( cur - begin ));
            }
            text.append( cur, static_cast<size_t>( next - cur ));
        }
        cur = next;
    }

    if ( names.empty() ) {
        return true;
    }
    if ( positional ) {
        names.clear();
        return false;
    }
    rewritten.swap( text );
    return true;
}

// Primary function which parses the connection string/DSN.
void conn_string_parser:: parse_conn_string( void )
{
    States state = FirstKeyValuePair; // starting state
    int start_pos = -1;

    try {

        while( !this->is_eos() ) {

            switch( state ) {

                case FirstKeyValuePair:
                {
                    // discard leading spaces
                    if( !next() || !discard_white_spaces() ) {

                        THROW_PDO_ERROR( this->ctx, PDO_SQLSRV_ERROR_INVALID_DSN_STRING ); //EOS
                    }

                    state = Key;
                    break;
                }

                case Key:
                {
                    start_pos = this->pos;

                    // read the key name
                    while( this->orig_str[pos] != '=' ) {

                        if( !next() ) {

                            THROW_PDO_ERROR( this->ctx, PDO_SQLSRV_ERROR_DSN_STRING_ENDED_UNEXPECTEDLY ); //EOS
                        }
                    }

                    this->validate_key( &( this->orig_str[start_pos] ), ( pos - start_pos ) );

                    state = Value;

                    break;
                }

                case Value:
                {
                    SQLSRV_ASSERT(( this->orig_str[pos] == '=' ), "conn_string_parser:: parse_conn_string: "
                                   "Equal was expected" );

                    next(); // skip "="

                    // if EOS encountered after 0 or more spaces OR semi-colon encountered.
                    if( !discard_white_spaces() || this->orig_str[pos] == ';' ) {

                        add_conn_option( NULL, 0 );

                        if( this->is_eos() ) {

                            break; // EOS
                        }
                        else {

                            // this->orig_str[pos] == ';'
                            state = NextKeyValuePair;
                        }
                    }

                    // if LCB
                    else if( this->orig_str[pos] == '{' ) {

                        start_pos = this->pos; // starting character is LCB
                        state = ValueContent1;
                    }

                    // If NonSP-LCB-SC
                    else  {

                        start_pos = this->pos;
                        state = ValueContent2;
                    }

                    break;
                }

                case ValueContent1:
                {
                    while ( this->orig_str[pos] != '}' ) {

                        if ( ! next() ) {

                            THROW_PDO_ERROR( this->ctx, PDO_SQLSRV_ERROR_RCB_MISSING_IN_DSN_VALUE, this->current_key_name, NULL );
                        }
                    }

                    // If we reached here than RCB encountered
                    state = RCBEncountered;

                    break;
                }

                case ValueContent2:
                {
                    while( this->orig_str[pos] != ';' ) {

                        if( ! next() ) {

                            break; //EOS
                        }
                    }

                    if( !this->is_eos() && this->orig_str[pos] == ';' ) {

                        // semi-colon encountered, so go to next key-value pair
                        state = NextKeyValuePair;
                    }

                    add_conn_option( &( this->orig_str[start_pos] ), this->pos - start_pos );

                    SQLSRV_ASSERT((( state == NextKeyValuePair ) || ( this->is_eos() )),
                                  "conn_string_parser::parse_conn_string: Invalid state encountered " );

                    break;
                }

                case RCBEncountered:
                {

                    // Read the next character after RCB.
                    if( !next() ) {

                        // EOS
                        add_conn_option( &( this->orig_str[start_pos] ), this->pos - start_pos );
                        break;
                    }

                    SQLSRV_ASSERT( !this->is_eos(), "conn_string_parser::parse_conn_string: Unexpected EOS encountered" );

                    // if second RCB encountered than go back to ValueContent1
                    if( this->orig_str[pos] == '}' ) {

                        if( !next() ) {

                            // EOS after a second RCB is error
                            THROW_PDO_ERROR( this->ctx, SQLSRV_ERROR_UNESCAPED_RIGHT_BRACE_IN_DSN, this->current_key_name, NULL );
                        }

                        state = ValueContent1;
                        break;
                    }

                    int end_pos = this->pos;

                    // discard any trailing white-spaces.
                    if( this->is_white_space( this->orig_str[pos] )) {

                        if( ! this->discard_white_spaces() ) {

                            //EOS
                            add_conn_option( &( this->orig_str[start_pos] ), end_pos - start_pos );
                            break;
                        }
                    }

                    // if semi-colon than go to next key-value pair
                    if ( this->orig_str[pos] == ';' ) {

                        add_conn_option( &( this->orig_str[start_pos] ), end_pos - start_pos );
                        state = NextKeyValuePair;
                        break;
                    }

                    // Non - (RCB, SP*, SC, EOS) character. Any other character after an RCB is an error.
                    THROW_PDO_ERROR( this->ctx, PDO_SQLSRV_ERROR_INVALID_DSN_VALUE, this->current_key_name, NULL );
                    break;
                }
                case NextKeyValuePair:
                {
                    SQLSRV_ASSERT(( this->orig_str[pos] == ';' ),
                                  "conn_string_parser::parse_conn_string: semi-colon was expected." );

                    // Call next() to skip the semi-colon.
                    if( !next() || !this->discard_white_spaces() ) {

                        // EOS
                        break;
                    }

                    if( this->orig_str[pos] == ';' ) {

                        // a second semi-colon is error case.
                        THROW_PDO_ERROR( this->ctx, PDO_SQLSRV_ERROR_EXTRA_SEMI_COLON_IN_DSN_STRING, this->pos, NULL );
                    }

                    else {

                        // any other character leads to the next key
                        state = Key;
                        break;
                    }
                } //case NextKeyValuePair
            } // switch
        } //while
    }
    catch( pdo::PDOException& ) {

        throw;
    }
}

// Primary function which parses out the placeholders from a sql string. It uses the same lexer as
// pdo_sqlsrv_sql_scanner so that its placeholders match the ones PDO substitutes, in the same order.
void sql_string_parser::parse_sql_string( void ) {
    const char* begin = this->orig_str;
    const char* end = begin + this->len;
    const char* cur = begin;

    while ( cur < end ) {
        const char* tok = cur;
        int token = pdo_sqlsrv_lex_sql_token( cur, end, this->system_encoding, &cur );

        if ( token == PDO_SQLSRV_SQL_TOKEN_BIND ) {
            // like PDO, ignore a named marker that directly follows an alphanumeric character
            if ( tok > begin && isalnum( static_cast<unsigned char>( tok[-1] ))) {
                continue;
            }
            add_key_value_pair( tok, static_cast<int>( cur - tok ));
        }
        else if ( token == PDO_SQLSRV_SQL_TOKEN_BIND_POS ) {
            // add dummy value to placeholders ht to keep count of the number of placeholders
            add_key_int_value_pair( this->current_key );
        }
        else {
            continue;
        }

        // if an '=' is right after a placeholder, it means the placeholder is for output parameters
        //  and emulate prepare does not support output parameters
        const char* p = cur;
        while ( p < end && is_white_space( *p )) {
            ++p;
        }
        if ( p < end && *p == '=' ) {
            THROW_PDO_ERROR( this->ctx, PDO_SQLSRV_ERROR_EMULATE_INOUT_UNSUPPORTED );
        }
        this->current_key++;
    }
}