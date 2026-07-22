Authentication & Login Flow - User Apps
Authentication Steps
Note: Due to SEBI’s retail algo trading regulations, changes to its usage may take effect on April 1, 2026. Please refer to the link for further details.

The login flow is as follows:

Navigate to the Login API endpoint
After successful login, user is redirected to the redirect uri with the auth_code
POST the auth_code and appIdHash (SHA-256 of api_id + app_secret) to Validate Authcode API endpoint
Obtain the access_token use that for all the subsequent requests


Request Parameters for Step 1
Request Attributes
Attribute	Data Type	Description
client_id	string	This is the app_id which you have received after creating the app.
Eg: “qwerty-100”
redirect_uri	string	This is where the user will be redirected after successful login.
Eg: https://trade.fyers.in/api-login/redirect-uri/index.html
This should be the same as what was provided at the time of app creation
response_type	string	This value must always be “code”
state	string	You send a random value. The same value will be returned after successful login to the redirect uri.
Eg: “abcdefg”
Response Attributes
Attribute	Data Type	Description
s	string	ok / error
code	int	This is the code to identify specific responses
message	string	This is the message to identify the specific error responses
auth_code	string	String value which will be used to generate the access_token
state	string	This value is returned as is from the first request


Request samples
cURLPythonNodeWeb modular APIC#JavaGoC

Copy
curl --location --request GET 'https://api-t1.fyers.in/api/v3/generate-authcode?client_id=SPXXXXE7-100&redirect_uri=https://trade.fyers.in/api-login/redirect-uri/index.html&response_type=code&state=sample_state'
Request Parameters for Step 2
Request Attributes
Attribute	Data Type	Description
grant_type	string	This value must always be “authorization_code
appIdHash	string	SHA-256 of api_id + app_secret
Eg: SHA-256 of app_id:app_secret is
7c7120d2b5004f8de22d8dc2da0453b4d7e6211e37a4108b83712
66ecff00498
You can use this online tool for reference
code	string	This is the auth_code which is received from the first step
Response Attributes
Attribute	Data Type	Description
s	string	ok / error
code	int	This is the code to identify specific responses
message	string	This is the message to identify the specific error responses
access_token	string	This value will be used for all the subsequent requests.


Request samples
cURLPythonNodeWeb modular APIC#JavaGoC

Copy
curl --location --request POST 'https://api-t1.fyers.in/api/v3/validate-authcode' \
--header 'Content-Type: application/json' \
--data-raw '{
    "grant_type":"authorization_code",  
    "appIdHash":"c3efb1075ef2332b3a4ec7d44b0f05c1********************",
    "code":"eyJ0eXAi*******.eyJpc3MiOiJhcGkubG9********.r_65Awa1kGdsNTAgD******"
}'

----------------------------------------------------------------------------------
Sample Success Response               
----------------------------------------------------------------------------------          

{
  's': 'ok',
  'code': 200,
  'message': '',
  'access_token': 'eyJ0eXAiOi***.eyJpc3MiOiJh***.HrSubihiFKXOpUOj_7***',
  'refresh_token': 'eyJ0eXAiO***.eyJpc3MiOiJh***.67mXADDLrrleuEH_EE***'
}
Refresh Token
Note: Refresh token will be discontinued from 1st April.

When we validate the auth code to generate the access token, a refresh token is also sent in the response.

The refresh token has a validity of 15 days. A new access token can be generated using the refresh token as long as the refresh token is valid.

The following parameters must be passed in the body for the POST request

Attribute	Data Type	Description
grant_type	string	The grant_type parameter must be set to “refresh_token”.
appIdHash	string	SHA-256 of api_id + app_secret. Eg: SHA-256 of app_id:app_secret is c7120d2b5004f8de22d8dc2da0453b4d7e6211e37a4108b8371266ecff00498. You can use this online tool for reference (https://emn178.github.io/online-tools/sha256.html)
refresh_token	string	The refresh token previously issued to the client from the validate auth code API
pin	string	The user's pin


Request samples
cURL

Copy
curl --location --request POST 'https://api-t1.fyers.in/api/v3/validate-refresh-token' \
--header 'Content-Type: application/json' \
--data-raw '{
  "grant_type": "refresh_token",
  "appIdHash": "c3efb1075ef2332b3a4ec7d44b0f05c1********************",
  "refresh_token": "eyJ0eXAiOiJKV1***.eyJpc3MiOiJhcGkuZn***.5_Qpnd1nQXBw1T_wNJNFF***",
  "pin": "****"
}'

----------------------------------------------------------------------------------
Sample Success Response 
----------------------------------------------------------------------------------

{
    "s": "ok",
    "code": 200,
    "message": "",
    "access_token": "eyJ0eXAiOiJK***.eyJpc3MiOiJhcGkuZnllcnM***.IzcuRxg4tnXiULCx3***"
}
Best Practices
These are the recommended best practises that you should follow while using the APIs

Never share your app_secret with anyone
Never share your access_token with anyone
Do not provide trading permissions unless you want to use the app to place orders
Provide a redirect_uri which is in your control rather than a public endpoint such as google.com
You should send a random value in the state parameter and verify whether the same value has been returned to you


Authentication & Login Flow - Third Party Apps
OAuth2 is authentication flow for Third Party Apps

OAuth2 - Auth Flow
This is a simple OAuth 2 Authentication Flows.

This is recommended for applications which have a backend server which can authenticate the second step
This is not recommended for Single Page Applications (SPA)
Diagram
Request Parameters for Step 1
You need to navigate the user to the FYERS login url with the correct get parameters
Request Attributes
Attribute	Data Type	Description
client_id	string	This is the app_id which you have received after creating the app.
Eg: “qwerty-102”
redirect_uri	string	This is where the user will be redirected after successful login.
Eg:
https://trade.fyers.in/api-login/redirect-uri/index.html
This should be the same as what was provided at the time of app creation
response_type	string	This value must always be “code”
state	string	You send a random value. The same value will be returned after successful login to the redirect uri.
Eg: “abcdefg”
Response Attributes
Attribute	Data Type	Description
s	string	ok / error
code	int	This is the code to identify specific responses
message	string	This is the message to identify the specific error responses
auth_code	string	String value which will be used to generate the access_token
state	string	This value is returned as is from the first request
Request Parameters for Step 2
Request Attributes
Attribute	Data Type	Description
grant_type	string	This value must always be “authorization_code”
appIdHash	string	SHA-256 of api_id + app_secret
Eg: SHA-256 of app_id:app_secret is
c7120d2b5004f8de22d8dc2da0453b4d7e6211e37a4108b8371266ecff00498
You can use this online tool for reference
code	string	This is the auth_code which is received from the first step
Response Attributes
Attribute	Data Type	Description
s	string	ok / error
code	int	This is the code to identify specific responses
message	string	This is the message to identify the specific error responses
access_token	string	This value will be used for all the subsequent requests.


Request samples
cURL

Copy
curl -H "Content-Type: application/json" -X POST -d 
   '{
         "grant_type":"authorization_code","appIdHash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","code":"eyJ..."
   }' https://api-t1.fyers.in/api/v3/validate-authcode 

 ------------------------------------------------------------------------------------------------------------------------------------------
 Sample Success Response 
 ------------------------------------------------------------------------------------------------------------------------------------------
           
 {
   "s": "ok",
   "code": 200,
   "message": "",
   "access_token": "eyJ..."
 }
Best Practices
These are the recommended best practises that you should follow while using the APIs

Never share your app_secret with anyone
Never share your access_token with anyone
Do not provide trading permissions unless you want to use the app to place orders
Provide a redirect_uri which is in your control rather than a public endpoint such as google.com
You should send a random value in the state parameter and verify whether the same value has been returned to you
Do not store the app_secret in the front end. It should be securely kept without exposing it to third parties.


Sample Code
Postman Collection
We have created an extensive Postman collection which will make it easier for implementation. Kindly import the postman_collection & postman_environment_variables

Download and import the postman collection from here
Download and import the postman environment variables from here
You can check the sample Script to get started with from here
We have provided dummy data in the environment variables. Kindly update the correct values after you import it.
User
FyersModel Class (Python SDK)
When initialized, it requires parameters such as client_id and access_token for authentication.This class supports synchronous execution by default (is_async=False). Additionally, it enables logging functionality, allowing users to specify a log path (log_path) where logs will be stored. By default, the logging level is set to 'error', but users have the option to set it to 'debug' for more detailed logging information.

Arguments in FyersModel Class
Arguments	Data Type	Description
client_id	string	For authentication
access_token	string	For authentication
isAsync(optional)	boolean	Default value is False for synchronous flow, for asynchronous set it True
log_path(optional)	string	Specify the file path where you want to store the logs
log_level(optional)	string	By default, the logging level is set to 'ERROR', level can be set 'DEBUG' for more detailed logs.


Profile
This allows you to fetch basic details of the client.

Response Attributes
Attribute	Data Type	Description
name	string	Name of the client
display_name	string	Display name, if any, provided by the client
fy_id	string	The client id of the fyers user
image	string	URL link to the user’s profile picture, if any.
email_id	string	Email address of the client
pan	string	PAN of the client
pin_change_date	string	Date when last PIN was updated
pwd_change_date	string	Date when last password was updated
mobile_number	string	Registered mobile number
totp	boolean	Status of TOTP
pwd_to_expire	int	Number of days until the current password expires
ddpi_enabled	boolean	Status of DDPI
mtf_enabled	boolean	Status of MTF
Note: As per our privacy policy and in line with compliance requirements, PII (Personally Identifiable Information) information will be masked to safeguard customer information. If you notice any issues, please report to us at api-support@fyers.in for remedial action as may be necessary.